<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;

/**
 * Хранит текстовые метаданные файлов медиатеки (alt и подпись).
 *
 * JSON-файлы лежат вне public в storage/media-meta/{scope}/{path}.json
 * и повторяют структуру папок раздела.
 */
final class MediaMetadataService
{
    public const int MAX_ALT_LENGTH = 255;
    public const int MAX_CAPTION_LENGTH = 500;

    private const string ROOT = 'storage/media-meta';

    private const array SCOPE_ROOTS = [
        'covers' => 'images/posts',
        'editor' => 'uploads/editor',
    ];

    public function __construct(
        private readonly string $projectDir,
    ) {}

    /**
     * @return array{alt: string, caption: string}
     */
    public function get(string $scope, string $path): array
    {
        $metaPath = $this->metaPath($scope, $path);

        if (!is_file($metaPath) || is_link($metaPath)) {
            return ['alt' => '', 'caption' => ''];
        }

        $contents = @file_get_contents($metaPath);

        if ($contents === false) {
            return ['alt' => '', 'caption' => ''];
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return ['alt' => '', 'caption' => ''];
        }

        if (!is_array($data)) {
            return ['alt' => '', 'caption' => ''];
        }

        $alt = is_string($data['alt'] ?? null) ? $data['alt'] : '';
        $caption = is_string($data['caption'] ?? null) ? $data['caption'] : '';

        return [
            'alt' => $alt,
            'caption' => $caption,
        ];
    }

    /**
     * @return array{alt: string, caption: string}
     *
     * @throws DomainException
     */
    public function save(string $scope, string $path, string $alt, string $caption): array
    {
        $metaPath = $this->metaPath($scope, $path);
        $alt = $this->normalizeText($alt);
        $caption = $this->normalizeCaption($caption);

        if ($this->textLength($alt) > self::MAX_ALT_LENGTH) {
            throw new DomainException(sprintf('Alt-текст не должен превышать %d символов.', self::MAX_ALT_LENGTH));
        }

        if ($this->textLength($caption) > self::MAX_CAPTION_LENGTH) {
            throw new DomainException(sprintf('Подпись не должна превышать %d символов.', self::MAX_CAPTION_LENGTH));
        }

        if ($alt === '' && $caption === '') {
            $this->delete($scope, $path);

            return ['alt' => '', 'caption' => ''];
        }

        $this->ensureDirectory(dirname($metaPath));
        $encoded = json_encode(
            ['alt' => $alt, 'caption' => $caption],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        $tmpPath = $metaPath . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $written = @file_put_contents($tmpPath, $encoded) !== false && @rename($tmpPath, $metaPath);

        if (!$written) {
            @unlink($tmpPath);

            throw new DomainException('Не удалось сохранить метаданные файла.');
        }

        return ['alt' => $alt, 'caption' => $caption];
    }

    public function delete(string $scope, string $path): void
    {
        $metaPath = $this->metaPath($scope, $path);

        if (is_file($metaPath) || is_link($metaPath)) {
            @unlink($metaPath);
        }

        $this->pruneDirectories(dirname($metaPath));
    }

    /**
     * Переносит метаданные при переименовании или перемещении файла.
     *
     * @throws DomainException
     */
    public function moveFile(string $scope, string $fromPath, string $toPath): void
    {
        $source = $this->metaPath($scope, $fromPath);
        $target = $this->metaPath($scope, $toPath);

        if ($source === $target || (!is_file($source) && !is_link($source))) {
            return;
        }

        $this->ensureDirectory(dirname($target));

        if (!@rename($source, $target)) {
            throw new DomainException('Не удалось сохранить метаданные файла.');
        }

        $this->pruneDirectories(dirname($source));
    }

    /**
     * Переносит метаданные вложенных файлов при переименовании или перемещении папки.
     *
     * @throws DomainException
     */
    public function moveFolder(string $scope, string $fromFolder, string $toFolder): void
    {
        $source = $this->folderPath($scope, $fromFolder);
        $target = $this->folderPath($scope, $toFolder);

        if ($source === $target || !is_dir($source) || is_link($source)) {
            return;
        }

        $this->ensureDirectory(dirname($target));

        if (!@rename($source, $target)) {
            throw new DomainException('Не удалось сохранить метаданные папки.');
        }

        $this->pruneDirectories(dirname($source));
    }

    public function deleteFolder(string $scope, string $folder): void
    {
        $folderPath = $this->folderPath($scope, $folder);
        $this->removeDirectory($folderPath);
        $this->pruneDirectories(dirname($folderPath));
    }

    private function metaPath(string $scope, string $path): string
    {
        $root = $this->scopeRootPath($scope);
        $relative = $this->relativePath($scope, $path);

        return $root . '/' . $relative . '.json';
    }

    private function folderPath(string $scope, string $folder): string
    {
        $root = $this->scopeRootPath($scope);
        $folder = $this->normalizeFolderPath($folder);

        return $folder === '' ? $root : $root . '/' . $folder;
    }

    private function scopeRootPath(string $scope): string
    {
        if (!isset(self::SCOPE_ROOTS[$scope])) {
            throw new DomainException('Неизвестный раздел медиатеки.');
        }

        return $this->projectDir . '/' . self::ROOT . '/' . $scope;
    }

    private function relativePath(string $scope, string $path): string
    {
        $root = self::SCOPE_ROOTS[$scope] ?? null;

        if ($root === null) {
            throw new DomainException('Неизвестный раздел медиатеки.');
        }

        $path = str_replace('\\', '/', trim($path));

        if (!str_starts_with($path, $root . '/')) {
            throw new DomainException('Некорректный путь файла.');
        }

        $relative = substr($path, strlen($root) + 1);
        $segments = explode('/', $relative);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, "\0")) {
                throw new DomainException('Некорректный путь файла.');
            }
        }

        return $relative;
    }

    private function normalizeFolderPath(string $folder): string
    {
        $folder = str_replace('\\', '/', trim($folder));

        if ($folder === '') {
            return '';
        }

        if (str_starts_with($folder, '/') || str_contains($folder, "\0")) {
            throw new DomainException('Некорректный путь папки.');
        }

        $folder = rtrim($folder, '/');

        foreach (explode('/', $folder) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new DomainException('Некорректный путь папки.');
            }
        }

        return $folder;
    }

    private function normalizeText(string $value): string
    {
        return trim(str_replace(["\0", "\r\n", "\r"], ['', "\n", "\n"], $value));
    }

    private function normalizeCaption(string $value): string
    {
        return trim(str_replace("\0", '', $value));
    }

    private function textLength(string $value): int
    {
        $count = preg_match_all('/./us', $value);

        return $count === false ? strlen($value) : $count;
    }

    /**
     * @throws DomainException
     */
    private function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        if (!@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new DomainException('Не удалось подготовить хранилище метаданных.');
        }
    }

    private function pruneDirectories(string $directory): void
    {
        $root = $this->projectDir . '/' . self::ROOT;
        $rootReal = realpath($root);
        $current = $directory;

        while (true) {
            $current = rtrim($current, '/');

            if ($current === '' || !is_dir($current) || is_link($current)) {
                return;
            }

            $currentReal = realpath($current);

            if ($currentReal === false || $rootReal === false || $currentReal === $rootReal) {
                return;
            }

            if (!str_starts_with($currentReal, $rootReal . DIRECTORY_SEPARATOR)) {
                return;
            }

            $entries = @scandir($currentReal);

            if ($entries === false || count($entries) > 2) {
                return;
            }

            if (!@rmdir($currentReal)) {
                return;
            }

            $current = dirname($currentReal);
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (is_link($directory) || !is_dir($directory)) {
            if (is_file($directory) || is_link($directory)) {
                @unlink($directory);
            }

            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($directory);
    }
}
