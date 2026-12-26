<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use DomainException;

/**
 * Сводка медиатеки для дашборда: файлы, объём, неиспользуемые файлы и корзина.
 *
 * Результат summary() может кэшироваться в файл на CACHE_TTL_SECONDS секунд
 * (по умолчанию каталог кэша не задан и кэширование отключено).
 *
 * @phpstan-type MediaSummary array{
 *     files: int,
 *     bytes: int,
 *     size: string,
 *     unused: int,
 *     unused_bytes: int,
 *     unused_size: string,
 *     scopes: array<string, array{
 *         key: string,
 *         label: string,
 *         files: int,
 *         bytes: int,
 *         size: string,
 *         unused: int,
 *         unused_bytes: int,
 *         unused_size: string,
 *         url: string,
 *         unused_url: string,
 *         upload_url: string
 *     }>,
 *     trash: array{
 *         files: int,
 *         bytes: int,
 *         size: string,
 *         ttl_days: int,
 *         url: string
 *     },
 *     url: string,
 *     upload_url: string,
 *     refresh_url: string
 * }
 */
final class MediaLibrarySummaryService
{
    public const int CACHE_TTL_SECONDS = 300;

    private const int CACHE_VERSION = 1;
    private const string CACHE_FILENAME = 'media-library-summary.json';

    private const array SCOPE_LABELS = [
        'covers' => 'Обложки',
        'editor' => 'Изображения статей',
    ];

    private readonly Closure $clock;

    /**
     * @param (callable(): int)|null $clock
     */
    public function __construct(
        private readonly MediaManagerService $mediaManagerService,
        private readonly MediaReferenceService $mediaReferenceService,
        private readonly MediaTrashService $mediaTrashService,
        private readonly ?string $cacheDirectory = null,
        private readonly int $ttlSeconds = self::CACHE_TTL_SECONDS,
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn(): int => time();
    }

    /**
     * @return MediaSummary
     */
    public function summary(): array
    {
        $cached = $this->readCache();

        if ($cached !== null) {
            return $cached;
        }

        $scopes = [];
        $totalFiles = 0;
        $totalBytes = 0;
        $totalUnused = 0;
        $totalUnusedBytes = 0;

        foreach (self::SCOPE_LABELS as $scope => $label) {
            try {
                $items = $this->mediaManagerService->allFiles($scope);
            } catch (DomainException) {
                $items = [];
            }

            $paths = array_column($items, 'path');
            $usage = $paths === [] ? [] : $this->mediaReferenceService->usageMap($scope, $paths);
            $unusedItems = array_values(array_filter(
                $items,
                static fn(array $item): bool => ($usage[$item['path']] ?? 0) === 0,
            ));

            $files = count($items);
            $bytes = (int) array_sum(array_column($items, 'size'));
            $unused = count($unusedItems);
            $unusedBytes = (int) array_sum(array_column($unusedItems, 'size'));

            $scopes[$scope] = [
                'key' => $scope,
                'label' => $label,
                'files' => $files,
                'bytes' => $bytes,
                'size' => $this->formatBytes($bytes),
                'unused' => $unused,
                'unused_bytes' => $unusedBytes,
                'unused_size' => $this->formatBytes($unusedBytes),
                'url' => '/admin/media?scope=' . rawurlencode($scope),
                'unused_url' => '/admin/media?scope=' . rawurlencode($scope) . '&unused=1',
                'upload_url' => '/admin/media?scope=' . rawurlencode($scope) . '#upload',
            ];

            $totalFiles += $files;
            $totalBytes += $bytes;
            $totalUnused += $unused;
            $totalUnusedBytes += $unusedBytes;
        }

        $trashItems = $this->mediaTrashService->all();
        $trashBytes = (int) array_sum(array_column($trashItems, 'size'));

        $summary = [
            'files' => $totalFiles,
            'bytes' => $totalBytes,
            'size' => $this->formatBytes($totalBytes),
            'unused' => $totalUnused,
            'unused_bytes' => $totalUnusedBytes,
            'unused_size' => $this->formatBytes($totalUnusedBytes),
            'scopes' => $scopes,
            'trash' => [
                'files' => count($trashItems),
                'bytes' => $trashBytes,
                'size' => $this->formatBytes($trashBytes),
                'ttl_days' => MediaTrashService::TTL_DAYS,
                'url' => '/admin/media?tab=trash',
            ],
            'url' => '/admin/media',
            'upload_url' => '/admin/media#upload',
            'refresh_url' => '/admin/media/summary/refresh',
        ];

        $this->writeCache($summary);

        return $summary;
    }

    public function clearCache(): void
    {
        if ($this->cacheDirectory === null) {
            return;
        }

        $path = $this->cachePath();

        if (is_file($path) && !is_link($path)) {
            @unlink($path);
        }
    }

    /**
     * @return MediaSummary|null
     */
    private function readCache(): ?array
    {
        if ($this->cacheDirectory === null || $this->ttlSeconds < 1) {
            return null;
        }

        $path = $this->cachePath();

        if (!is_file($path) || is_link($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        try {
            $payload = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($payload)) {
            return null;
        }

        $version = $payload['version'] ?? null;
        $createdAt = $payload['created_at'] ?? null;
        $summary = $payload['summary'] ?? null;

        if ($version !== self::CACHE_VERSION || !is_int($createdAt) || !is_array($summary)) {
            return null;
        }

        $age = ($this->clock)() - $createdAt;

        if ($age < 0 || $age >= $this->ttlSeconds) {
            return null;
        }

        /** @var MediaSummary $summary */
        return $summary;
    }

    /**
     * @param MediaSummary $summary
     */
    private function writeCache(array $summary): void
    {
        if ($this->cacheDirectory === null || $this->ttlSeconds < 1) {
            return;
        }

        $directory = rtrim($this->cacheDirectory, '/\\');

        if ($directory === '') {
            return;
        }

        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            return;
        }

        if (is_link($directory)) {
            return;
        }

        try {
            $encoded = json_encode([
                'version' => self::CACHE_VERSION,
                'created_at' => ($this->clock)(),
                'summary' => $summary,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return;
        }

        $tempPath = $directory . '/.' . self::CACHE_FILENAME . '-' . bin2hex(random_bytes(6)) . '.tmp';

        if (@file_put_contents($tempPath, $encoded . "\n", LOCK_EX) === false) {
            return;
        }

        if (!@rename($tempPath, $this->cachePath())) {
            @unlink($tempPath);
        }
    }

    private function cachePath(): string
    {
        return rtrim((string) $this->cacheDirectory, '/\\') . '/' . self::CACHE_FILENAME;
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 Б';
        }

        if ($bytes < 1024) {
            return $bytes . ' Б';
        }

        $units = ['КБ', 'МБ', 'ГБ', 'ТБ'];
        $value = $bytes / 1024;
        $unitIndex = 0;

        while ($value >= 1024 && $unitIndex < count($units) - 1) {
            $value /= 1024;
            ++$unitIndex;
        }

        $decimals = $value >= 100 ? 0 : 1;
        $formatted = number_format($value, $decimals, ',', ' ');

        if (str_ends_with($formatted, ',0')) {
            $formatted = substr($formatted, 0, -2);
        }

        return $formatted . ' ' . $units[$unitIndex];
    }
}
