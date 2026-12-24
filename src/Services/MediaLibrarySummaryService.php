<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;

/**
 * Сводка медиатеки для дашборда: файлы, объём, неиспользуемые файлы и корзина.
 */
final class MediaLibrarySummaryService
{
    private const array SCOPE_LABELS = [
        'covers' => 'Обложки',
        'editor' => 'Изображения статей',
    ];

    public function __construct(
        private readonly MediaManagerService $mediaManagerService,
        private readonly MediaReferenceService $mediaReferenceService,
        private readonly MediaTrashService $mediaTrashService,
    ) {}

    /**
     * @return array{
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
     *     upload_url: string
     * }
     */
    public function summary(): array
    {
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

        return [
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
        ];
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
