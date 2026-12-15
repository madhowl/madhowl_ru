<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Лениво генерирует WebP-превью для изображений медиатеки.
 *
 * Превью лежат вне разделов медиатеки, в public/uploads/thumbs/{scope}/…,
 * и повторяют структуру папок раздела.
 */
final class MediaThumbnailService
{
    private const array SCOPE_ROOTS = [
        'covers' => 'images/posts',
        'editor' => 'uploads/editor',
    ];

    private const int MAX_WIDTH = 480;
    private const int WEBP_QUALITY = 80;
    private const string THUMBS_ROOT = 'uploads/thumbs';

    public function __construct(
        private readonly string $projectDir,
    ) {}

    /**
     * Возвращает относительный путь превью, создавая его при необходимости.
     * null означает, что превью не нужно или не удалось — используйте оригинал.
     */
    public function ensure(string $scope, string $relativePath): ?string
    {
        $target = $this->targetRelative($scope, $relativePath);

        if ($target === null) {
            return null;
        }

        $source = $this->projectDir . '/public/' . $relativePath;

        if (!is_file($source) || is_link($source)) {
            return null;
        }

        $absoluteTarget = $this->projectDir . '/public/' . $target;

        if (is_file($absoluteTarget)) {
            return $target;
        }

        $info = @getimagesize($source);

        if ($info === false) {
            return null;
        }

        [$width, $height, $type] = $info;

        if ($width <= self::MAX_WIDTH) {
            return null;
        }

        $loader = match ($type) {
            IMAGETYPE_JPEG => 'imagecreatefromjpeg',
            IMAGETYPE_PNG => 'imagecreatefrompng',
            IMAGETYPE_WEBP => 'imagecreatefromwebp',
            default => null,
        };

        if ($loader === null) {
            return null;
        }

        $image = @$loader($source);

        if ($image === false) {
            return null;
        }

        $targetWidth = self::MAX_WIDTH;
        $targetHeight = max(1, (int) round($height * ($targetWidth / $width)));
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);

        if ($canvas === false) {
            imagedestroy($image);

            return null;
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);

        if ($transparent !== false) {
            imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $transparent);
        }

        imagecopyresampled(
            $canvas,
            $image,
            0,
            0,
            0,
            0,
            $targetWidth,
            $targetHeight,
            $width,
            $height
        );

        imagedestroy($image);

        $directory = dirname($absoluteTarget);

        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            imagedestroy($canvas);

            return null;
        }

        $saved = imagewebp($canvas, $absoluteTarget, self::WEBP_QUALITY);
        imagedestroy($canvas);

        return $saved ? $target : null;
    }

    public function delete(string $scope, string $relativePath): void
    {
        $target = $this->targetRelative($scope, $relativePath);

        if ($target === null) {
            return;
        }

        $absolute = $this->projectDir . '/public/' . $target;

        if (is_file($absolute) && !is_link($absolute)) {
            @unlink($absolute);
        }
    }

    public function deleteFolder(string $scope, string $folderPath): void
    {
        if (!isset(self::SCOPE_ROOTS[$scope])) {
            return;
        }

        $folderPath = trim(str_replace('\\', '/', $folderPath), '/');

        if ($folderPath === '' || in_array('..', explode('/', $folderPath), true)) {
            return;
        }

        $root = $this->projectDir . '/public/' . self::THUMBS_ROOT . '/' . $scope;
        $absolute = $root . '/' . $folderPath;

        if (!is_dir($absolute) || is_link($absolute)) {
            return;
        }

        $rootReal = realpath($root);
        $absoluteReal = realpath($absolute);

        if (
            $rootReal === false
            || $absoluteReal === false
            || ($absoluteReal !== $rootReal && !str_starts_with($absoluteReal, $rootReal . DIRECTORY_SEPARATOR))
        ) {
            return;
        }

        $this->removeDirectory($absolute);
    }

    /**
     * @return string|null относительный путь от public/
     */
    private function targetRelative(string $scope, string $relativePath): ?string
    {
        $root = self::SCOPE_ROOTS[$scope] ?? null;

        if ($root === null || !str_starts_with($relativePath, $root . '/')) {
            return null;
        }

        $rest = substr($relativePath, strlen($root) + 1);

        if ($rest === '' || in_array('..', explode('/', $rest), true)) {
            return null;
        }

        return self::THUMBS_ROOT . '/' . $scope . '/' . $rest . '.webp';
    }

    private function removeDirectory(string $directory): void
    {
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
