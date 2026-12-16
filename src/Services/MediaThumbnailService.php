<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\ImageOrientation;

/**
 * Лениво генерирует WebP-превью для изображений медиатеки.
 *
 * Превью лежат вне разделов медиатеки, в public/uploads/thumbs/{scope}/…,
 * и повторяют структуру папок раздела. Для каждого файла создаются два размера:
 * 480 px и 960 px (retina).
 */
final class MediaThumbnailService
{
    private const array SCOPE_ROOTS = [
        'covers' => 'images/posts',
        'editor' => 'uploads/editor',
    ];

    private const int BASE_WIDTH = 480;
    private const int RETINA_WIDTH = 960;
    private const int WEBP_QUALITY = 80;
    private const string THUMBS_ROOT = 'uploads/thumbs';
    private const string RETINA_SUFFIX = '@2x';

    public function __construct(
        private readonly string $projectDir,
    ) {}

    /**
     * Возвращает относительный путь базового превью, создавая его при необходимости.
     * null означает, что превью не нужно или не удалось — используйте оригинал.
     */
    public function ensure(string $scope, string $relativePath): ?string
    {
        return $this->ensureAll($scope, $relativePath)['base'];
    }

    /**
     * Создаёт базовое и retina-превью, если они отсутствуют или устарели.
     *
     * @return array{base: string|null, retina: string|null, version: int} относительные пути от public/
     */
    public function ensureAll(string $scope, string $relativePath): array
    {
        $targets = $this->targets($scope, $relativePath);
        $source = $this->projectDir . '/public/' . $relativePath;

        if ($targets === null || !is_file($source) || is_link($source)) {
            return ['base' => null, 'retina' => null, 'version' => 0];
        }

        $version = @filemtime($source);
        $version = $version === false ? 0 : $version;
        $absolute = [
            'base' => $this->projectDir . '/public/' . $targets['base'],
            'retina' => $this->projectDir . '/public/' . $targets['retina'],
        ];
        $fresh = [
            'base' => $this->isFresh($source, $absolute['base']),
            'retina' => $this->isFresh($source, $absolute['retina']),
        ];

        $info = @getimagesize($source);

        if ($info === false) {
            return ['base' => null, 'retina' => null, 'version' => $version];
        }

        [$width, $height, $type] = $info;
        $orientation = $this->readOrientation($source, $type);

        if ($orientation >= 5) {
            $width = $height;
        }

        $needsRetina = $width > self::RETINA_WIDTH;

        if ($width <= self::BASE_WIDTH) {
            $this->remove($absolute['base']);
            $this->remove($absolute['retina']);

            return ['base' => null, 'retina' => null, 'version' => $version];
        }

        if (!$needsRetina) {
            $this->remove($absolute['retina']);
        }

        if ($fresh['base'] && (!$needsRetina || $fresh['retina'])) {
            return [
                'base' => $targets['base'],
                'retina' => $needsRetina ? $targets['retina'] : null,
                'version' => $version,
            ];
        }

        $loader = match ($type) {
            IMAGETYPE_JPEG => 'imagecreatefromjpeg',
            IMAGETYPE_PNG => 'imagecreatefrompng',
            IMAGETYPE_WEBP => 'imagecreatefromwebp',
            default => null,
        };

        if ($loader === null) {
            return ['base' => null, 'retina' => null, 'version' => $version];
        }

        $image = @$loader($source);

        if ($image === false) {
            return ['base' => null, 'retina' => null, 'version' => $version];
        }

        $image = ImageOrientation::apply($image, $orientation);
        $width = imagesx($image);
        $height = imagesy($image);
        $result = ['base' => null, 'retina' => null, 'version' => $version];

        if ($fresh['base']) {
            $result['base'] = $targets['base'];
        } else {
            $result['base'] = $this->write(
                $image,
                $width,
                $height,
                self::BASE_WIDTH,
                $targets['base'],
                $absolute['base']
            );
        }

        if ($needsRetina) {
            if ($fresh['retina']) {
                $result['retina'] = $targets['retina'];
            } else {
                $result['retina'] = $this->write(
                    $image,
                    $width,
                    $height,
                    self::RETINA_WIDTH,
                    $targets['retina'],
                    $absolute['retina']
                );
            }
        }

        imagedestroy($image);

        return $result;
    }

    /**
     * Сохраняет одиночное WebP-превью (до 480 px) в произвольный файл, например в корзину.
     */
    public function storePreview(string $source, string $targetAbsolute): bool
    {
        if (!is_file($source) || is_link($source)) {
            return false;
        }

        $info = @getimagesize($source);

        if ($info === false) {
            return false;
        }

        [$width, $height, $type] = $info;
        $loader = match ($type) {
            IMAGETYPE_JPEG => 'imagecreatefromjpeg',
            IMAGETYPE_PNG => 'imagecreatefrompng',
            IMAGETYPE_WEBP => 'imagecreatefromwebp',
            default => null,
        };

        if ($loader === null) {
            return false;
        }

        $image = @$loader($source);

        if ($image === false) {
            return false;
        }

        $orientation = $this->readOrientation($source, $type);
        $image = ImageOrientation::apply($image, $orientation);
        $width = imagesx($image);
        $height = imagesy($image);
        $result = $this->write(
            $image,
            $width,
            $height,
            min(self::BASE_WIDTH, $width),
            basename($targetAbsolute),
            $targetAbsolute
        );

        imagedestroy($image);

        return $result !== null;
    }

    public function delete(string $scope, string $relativePath): void
    {
        $targets = $this->targets($scope, $relativePath);

        if ($targets === null) {
            return;
        }

        foreach ($targets as $target) {
            $this->remove($this->projectDir . '/public/' . $target);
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
     * @return array{base: string, retina: string}|null относительные пути от public/
     */
    private function targets(string $scope, string $relativePath): ?array
    {
        $root = self::SCOPE_ROOTS[$scope] ?? null;

        if ($root === null || !str_starts_with($relativePath, $root . '/')) {
            return null;
        }

        $rest = substr($relativePath, strlen($root) + 1);

        if ($rest === '' || in_array('..', explode('/', $rest), true)) {
            return null;
        }

        $base = self::THUMBS_ROOT . '/' . $scope . '/' . $rest;

        return [
            'base' => $base . '.webp',
            'retina' => $base . self::RETINA_SUFFIX . '.webp',
        ];
    }

    private function isFresh(string $source, string $target): bool
    {
        if (!is_file($target) || is_link($target)) {
            return false;
        }

        $sourceTime = @filemtime($source);
        $targetTime = @filemtime($target);

        return $sourceTime !== false && $targetTime !== false && $targetTime >= $sourceTime;
    }

    private function write(
        \GdImage $image,
        int $width,
        int $height,
        int $targetWidth,
        string $relative,
        string $absolute,
    ): ?string {
        $targetHeight = max(1, (int) round($height * ($targetWidth / $width)));
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);

        if ($canvas === false) {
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

        $directory = dirname($absolute);

        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            imagedestroy($canvas);

            return null;
        }

        if (is_link($absolute)) {
            @unlink($absolute);
        }

        $saved = imagewebp($canvas, $absolute, self::WEBP_QUALITY);
        imagedestroy($canvas);

        return $saved ? $relative : null;
    }

    private function readOrientation(string $source, int $type): int
    {
        if ($type !== IMAGETYPE_JPEG || !function_exists('exif_read_data')) {
            return 1;
        }

        $exif = @exif_read_data($source);

        if (!is_array($exif)) {
            return 1;
        }

        $orientation = (int) ($exif['Orientation'] ?? 1);

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    private function remove(string $absolute): void
    {
        if (is_file($absolute) || is_link($absolute)) {
            @unlink($absolute);
        }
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
