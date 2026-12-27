<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;

/**
 * Хранит удалённые файлы медиатеки в storage/trash/media/{id}.
 *
 * Каждая запись содержит исходный файл, meta.json и превью thumb.webp.
 * Через 7 дней запись считается просроченной и удаляется CLI-командой.
 */
final class MediaTrashService
{
    public const int TTL_DAYS = 7;
    public const int TTL_SECONDS = self::TTL_DAYS * 24 * 60 * 60;

    private const string TRASH_ROOT = 'storage/trash/media';
    private const string META_FILENAME = 'meta.json';
    private const string THUMB_FILENAME = 'thumb.webp';
    private const string ID_PATTERN = '/^[a-f0-9]{32}$/';
    private const string STORED_PATTERN = '/^original\.(jpg|jpeg|png|webp)$/';

    private const array SCOPE_ROOTS = [
        'covers' => 'images/posts',
        'editor' => 'uploads/editor',
    ];

    public function __construct(
        private readonly string $projectDir,
        private readonly MediaThumbnailService $thumbnailService,
    ) {}

    /**
     * Перемещает файл в корзину и сохраняет метаданные с превью.
     *
     * @param array{name: string, path: string, size: int, width: int, height: int, modified_at: string} $item
     * @param array{alt?: string, caption?: string} $metadata
     *
     * @throws DomainException
     */
    public function put(
        string $scope,
        string $path,
        array $item,
        string $sourceAbsolute,
        ?string $publicThumbnailAbsolute = null,
        array $metadata = [],
    ): string {
        if (!isset(self::SCOPE_ROOTS[$scope]) || !str_starts_with($path, self::SCOPE_ROOTS[$scope] . '/')) {
            throw new DomainException('Некорректный путь файла.');
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true) || !is_file($sourceAbsolute) || is_link($sourceAbsolute)) {
            throw new DomainException('Файл не найден.');
        }

        $id = bin2hex(random_bytes(16));
        $directory = $this->trashRoot() . '/' . $id;

        if (!@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new DomainException('Не удалось подготовить корзину.');
        }

        $thumbPath = $directory . '/' . self::THUMB_FILENAME;
        $hasThumb = false;

        if ($publicThumbnailAbsolute !== null && is_file($publicThumbnailAbsolute) && !is_link($publicThumbnailAbsolute)) {
            $hasThumb = @copy($publicThumbnailAbsolute, $thumbPath);
        }

        if (!$hasThumb) {
            $hasThumb = $this->thumbnailService->storePreview($sourceAbsolute, $thumbPath);
        }

        if (!$hasThumb && is_file($thumbPath)) {
            @unlink($thumbPath);
        }

        $stored = 'original.' . $extension;
        $storedPath = $directory . '/' . $stored;

        if (!$this->moveFile($sourceAbsolute, $storedPath)) {
            $this->removeDirectory($directory);

            throw new DomainException('Не удалось переместить файл в корзину.');
        }

        $now = (new \DateTimeImmutable())->getTimestamp();
        $meta = [
            'id' => $id,
            'scope' => $scope,
            'path' => $path,
            'name' => $item['name'],
            'size' => $item['size'],
            'width' => $item['width'],
            'height' => $item['height'],
            'modified_at' => $item['modified_at'],
            'deleted_at' => $now,
            'expires_at' => $now + self::TTL_SECONDS,
            'stored' => $stored,
            'alt' => is_string($metadata['alt'] ?? null) ? $metadata['alt'] : '',
            'caption' => is_string($metadata['caption'] ?? null) ? $metadata['caption'] : '',
        ];

        $metaPath = $directory . '/' . self::META_FILENAME;
        $metaTmp = $metaPath . '.tmp';
        $written = false;

        try {
            $encoded = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $written = @file_put_contents($metaTmp, $encoded) !== false && @rename($metaTmp, $metaPath);
        } catch (\Throwable) {
            $written = false;
        }

        if (!$written) {
            @unlink($metaTmp);
            $this->moveFile($storedPath, $sourceAbsolute);
            $this->removeDirectory($directory);

            throw new DomainException('Не удалось сохранить данные корзины.');
        }

        return $id;
    }

    /**
     * @return array<int, array{
     *     id: string,
     *     scope: string,
     *     path: string,
     *     name: string,
     *     size: int,
     *     width: int,
     *     height: int,
     *     modified_at: string,
     *     deleted_at: int,
     *     expires_at: int,
     *     stored: string,
     *     alt: string,
     *     caption: string,
     *     has_thumb: bool
     * }>
     */
    public function all(): array
    {
        $root = $this->trashRoot();

        if (!is_dir($root) || is_link($root)) {
            return [];
        }

        $items = [];

        foreach (new \DirectoryIterator($root) as $entry) {
            if (!$entry->isDir() || $entry->isDot() || $entry->isLink()) {
                continue;
            }

            $id = $entry->getFilename();

            if (preg_match(self::ID_PATTERN, $id) !== 1) {
                continue;
            }

            $item = $this->readMeta($entry->getPathname(), $id);

            if ($item !== null) {
                $items[] = $item;
            }
        }

        usort(
            $items,
            static fn(array $left, array $right): int => [$right['deleted_at'], $right['id']] <=> [$left['deleted_at'], $left['id']]
        );

        return $items;
    }

    /**
     * @return array{
     *     id: string,
     *     scope: string,
     *     path: string,
     *     name: string,
     *     size: int,
     *     width: int,
     *     height: int,
     *     modified_at: string,
     *     deleted_at: int,
     *     expires_at: int,
     *     stored: string,
     *     alt: string,
     *     caption: string,
     *     has_thumb: bool,
     *     directory: string,
     *     stored_path: string
     * }|null
     */
    public function get(string $id): ?array
    {
        $directory = $this->directoryFor($id);

        if ($directory === null) {
            return null;
        }

        $record = $this->readMeta($directory, $id);

        if ($record === null) {
            return null;
        }

        return $record + [
            'directory' => $directory,
            'stored_path' => $directory . '/' . $record['stored'],
        ];
    }

    /**
     * @throws DomainException
     */
    public function restoreTo(string $id, string $destinationAbsolute): void
    {
        $record = $this->get($id);

        if ($record === null) {
            throw new DomainException('Файл в корзине не найден.');
        }

        if (file_exists($destinationAbsolute) || is_link($destinationAbsolute)) {
            throw new DomainException('Файл с таким именем уже существует.');
        }

        if (!is_file($record['stored_path']) || is_link($record['stored_path'])) {
            throw new DomainException('Файл в корзине повреждён.');
        }

        if (!$this->moveFile($record['stored_path'], $destinationAbsolute)) {
            throw new DomainException('Не удалось восстановить файл.');
        }

        $this->removeDirectory($record['directory']);
    }

    /**
     * @throws DomainException
     */
    public function delete(string $id): void
    {
        $directory = $this->directoryFor($id);

        if ($directory === null) {
            throw new DomainException('Файл в корзине не найден.');
        }

        $this->removeDirectory($directory);
    }

    public function empty(): int
    {
        $root = $this->trashRoot();

        if (!is_dir($root) || is_link($root)) {
            return 0;
        }

        $deleted = 0;

        foreach (new \DirectoryIterator($root) as $entry) {
            if (!$entry->isDir() || $entry->isDot() || $entry->isLink()) {
                continue;
            }

            if (preg_match(self::ID_PATTERN, $entry->getFilename()) !== 1) {
                continue;
            }

            $this->removeDirectory($entry->getPathname());
            ++$deleted;
        }

        return $deleted;
    }

    /**
     * Удаляет записи старше TTL. Возвращает ID просроченных записей.
     *
     * @return array<int, string>
     */
    public function purgeExpired(bool $dryRun = false, ?int $now = null): array
    {
        $root = $this->trashRoot();

        if (!is_dir($root) || is_link($root)) {
            return [];
        }

        $now ??= (new \DateTimeImmutable())->getTimestamp();
        $expired = [];

        foreach (new \DirectoryIterator($root) as $entry) {
            if (!$entry->isDir() || $entry->isDot() || $entry->isLink()) {
                continue;
            }

            $id = $entry->getFilename();

            if (preg_match(self::ID_PATTERN, $id) !== 1) {
                continue;
            }

            $record = $this->readMeta($entry->getPathname(), $id);
            $expiresAt = $record !== null
                ? $record['deleted_at'] + self::TTL_SECONDS
                : ((@filemtime($entry->getPathname()) ?: $now) + self::TTL_SECONDS);

            if ($expiresAt > $now) {
                continue;
            }

            $expired[] = $id;

            if (!$dryRun) {
                $this->removeDirectory($entry->getPathname());
            }
        }

        sort($expired);

        return $expired;
    }

    public function thumbnailPath(string $id): ?string
    {
        $directory = $this->directoryFor($id);

        if ($directory === null) {
            return null;
        }

        $path = $directory . '/' . self::THUMB_FILENAME;

        return is_file($path) && !is_link($path) ? $path : null;
    }

    private function trashRoot(): string
    {
        return $this->projectDir . '/' . self::TRASH_ROOT;
    }

    private function directoryFor(string $id): ?string
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            return null;
        }

        $root = $this->trashRoot();
        $directory = $root . '/' . $id;

        if (is_link($directory) || !is_dir($directory)) {
            return null;
        }

        $rootReal = realpath($root);
        $directoryReal = realpath($directory);

        if (
            $rootReal === false
            || $directoryReal === false
            || !str_starts_with($directoryReal, $rootReal . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        return $directory;
    }

    /**
     * @return array{
     *     id: string,
     *     scope: string,
     *     path: string,
     *     name: string,
     *     size: int,
     *     width: int,
     *     height: int,
     *     modified_at: string,
     *     deleted_at: int,
     *     expires_at: int,
     *     stored: string,
     *     alt: string,
     *     caption: string,
     *     has_thumb: bool
     * }|null
     */
    private function readMeta(string $directory, string $id): ?array
    {
        $metaPath = $directory . '/' . self::META_FILENAME;

        if (!is_file($metaPath) || is_link($metaPath)) {
            return null;
        }

        $contents = @file_get_contents($metaPath);

        if ($contents === false) {
            return null;
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($data) || ($data['id'] ?? null) !== $id) {
            return null;
        }

        $scope = $data['scope'] ?? null;
        $path = $data['path'] ?? null;
        $name = $data['name'] ?? null;
        $size = $data['size'] ?? null;
        $width = $data['width'] ?? null;
        $height = $data['height'] ?? null;
        $modifiedAt = $data['modified_at'] ?? null;
        $deletedAt = $data['deleted_at'] ?? null;
        $expiresAt = $data['expires_at'] ?? null;
        $stored = $data['stored'] ?? null;
        $alt = $data['alt'] ?? '';
        $caption = $data['caption'] ?? '';

        if (
            !is_string($scope)
            || !isset(self::SCOPE_ROOTS[$scope])
            || !is_string($path)
            || !str_starts_with($path, self::SCOPE_ROOTS[$scope] . '/')
            || !is_string($name)
            || $name === ''
            || !is_int($size)
            || $size < 0
            || !is_int($width)
            || $width <= 0
            || !is_int($height)
            || $height <= 0
            || !is_string($modifiedAt)
            || !is_int($deletedAt)
            || $deletedAt <= 0
            || !is_int($expiresAt)
            || $expiresAt <= 0
            || !is_string($stored)
            || preg_match(self::STORED_PATTERN, $stored) !== 1
            || !is_string($alt)
            || !is_string($caption)
        ) {
            return null;
        }

        $thumbPath = $directory . '/' . self::THUMB_FILENAME;

        return [
            'id' => $id,
            'scope' => $scope,
            'path' => $path,
            'name' => $name,
            'size' => $size,
            'width' => $width,
            'height' => $height,
            'modified_at' => $modifiedAt,
            'deleted_at' => $deletedAt,
            'expires_at' => $expiresAt,
            'stored' => $stored,
            'alt' => $alt,
            'caption' => $caption,
            'has_thumb' => is_file($thumbPath) && !is_link($thumbPath),
        ];
    }

    private function moveFile(string $source, string $destination): bool
    {
        if (@rename($source, $destination)) {
            return true;
        }

        if (!is_file($source) || is_link($source)) {
            return false;
        }

        if (!@copy($source, $destination)) {
            return false;
        }

        if (!@unlink($source)) {
            @unlink($destination);

            return false;
        }

        return true;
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
