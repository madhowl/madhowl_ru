<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Psr\Http\Message\UploadedFileInterface;

final class MediaManagerService
{
    private const array SCOPES = [
        'covers' => 'images/posts',
        'editor' => 'uploads/editor',
    ];

    private const array ALLOWED_TYPES = [
        'image/jpeg' => IMAGETYPE_JPEG,
        'image/png' => IMAGETYPE_PNG,
        'image/webp' => IMAGETYPE_WEBP,
    ];

    private const array EXTENSIONS = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
    ];

    private const int MAX_EDITOR_BYTES = 5 * 1024 * 1024;
    private const int MAX_EDITOR_DIMENSION = 1920;

    public function __construct(
        private readonly string $projectDir,
        private readonly CoverImageService $coverImageService,
    ) {}

    /**
     * @return array<int, array{name: string, path: string, size: int, width: int, height: int, modified_at: string}>
     */
    public function list(string $scope): array
    {
        $directory = $this->scopeDirectory($scope);

        if (!is_dir($directory)) {
            return [];
        }

        $items = [];

        foreach (new \DirectoryIterator($directory) as $file) {
            if (!$file->isFile() || !$this->isAllowedExtension($file->getExtension())) {
                continue;
            }

            $item = $this->item($scope, $file->getFilename());

            if ($item !== null) {
                $items[] = $item;
            }
        }

        usort(
            $items,
            static fn(array $left, array $right): int => [$right['modified_at'], $right['name']] <=> [$left['modified_at'], $left['name']]
        );

        return $items;
    }

    /**
     * @return array{name: string, path: string, size: int, width: int, height: int, modified_at: string}
     *
     * @throws DomainException
     */
    public function upload(string $scope, ?UploadedFileInterface $file): array
    {
        $this->scopeDirectory($scope);

        $path = $scope === 'covers'
            ? $this->coverImageService->store($file)
            : $this->storeEditorImage($file);

        if ($path === null) {
            throw new DomainException('Файл не выбран.');
        }

        $item = $this->item($scope, basename($path));

        if ($item === null) {
            throw new DomainException('Не удалось прочитать загруженный файл.');
        }

        return $item;
    }

    public function normalizeCoverPath(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }

        $path = str_replace('\\', '/', trim($path));

        if (preg_match('#^images/posts/[A-Za-z0-9][A-Za-z0-9._-]*$#', $path) !== 1) {
            return null;
        }

        if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return null;
        }

        $absolutePath = $this->projectDir . '/public/' . $path;

        return is_file($absolutePath) ? $path : null;
    }

    /**
     * @return array{name: string, path: string, size: int, width: int, height: int, modified_at: string}|null
     */
    private function item(string $scope, string $filename): ?array
    {
        $directory = $this->scopeDirectory($scope);
        $absolutePath = $directory . '/' . $filename;

        if (!is_file($absolutePath) || !$this->isAllowedExtension(pathinfo($filename, PATHINFO_EXTENSION))) {
            return null;
        }

        $size = @getimagesize($absolutePath);

        if ($size === false) {
            return null;
        }

        return [
            'name' => $filename,
            'path' => self::SCOPES[$scope] . '/' . $filename,
            'size' => (int) filesize($absolutePath),
            'width' => (int) $size[0],
            'height' => (int) $size[1],
            'modified_at' => gmdate('c', (int) filemtime($absolutePath)),
        ];
    }

    /**
     * @throws DomainException
     */
    private function storeEditorImage(?UploadedFileInterface $file): string
    {
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            throw new DomainException('Файл не выбран.');
        }

        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new DomainException('Не удалось загрузить изображение (код ошибки: ' . $file->getError() . ').');
        }

        $stream = $file->getStream();
        $stream->rewind();
        $contents = $stream->getContents();

        if ($contents === '') {
            throw new DomainException('Файл пуст.');
        }

        if (strlen($contents) > self::MAX_EDITOR_BYTES || (int) ($file->getSize() ?? 0) > self::MAX_EDITOR_BYTES) {
            throw new DomainException('Размер изображения не должен превышать 5 МБ.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        $imageInfo = @getimagesizefromstring($contents);

        if (
            $imageInfo === false
            || !is_string($mime)
            || !isset(self::ALLOWED_TYPES[$mime])
            || $imageInfo[2] !== self::ALLOWED_TYPES[$mime]
        ) {
            throw new DomainException('Поддерживаются изображения JPEG, PNG и WebP.');
        }

        $source = @imagecreatefromstring($contents);

        if ($source === false) {
            throw new DomainException('Поддерживаются изображения JPEG, PNG и WebP.');
        }

        $sourceWidth = (int) $imageInfo[0];
        $sourceHeight = (int) $imageInfo[1];
        $scale = min(1.0, self::MAX_EDITOR_DIMENSION / max($sourceWidth, $sourceHeight));
        $targetWidth = max(1, (int) round($sourceWidth * $scale));
        $targetHeight = max(1, (int) round($sourceHeight * $scale));
        $target = imagecreatetruecolor($targetWidth, $targetHeight);

        if ($target === false) {
            imagedestroy($source);

            throw new DomainException('Не удалось подготовить изображение.');
        }

        if ($imageInfo[2] === IMAGETYPE_JPEG) {
            $background = imagecolorallocate($target, 255, 255, 255);

            if ($background !== false) {
                imagefill($target, 0, 0, $background);
            }
        } else {
            imagealphablending($target, false);
            imagesavealpha($target, true);
            $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);

            if ($transparent !== false) {
                imagefilledrectangle($target, 0, 0, $targetWidth, $targetHeight, $transparent);
            }
        }

        imagecopyresampled(
            $target,
            $source,
            0,
            0,
            0,
            0,
            $targetWidth,
            $targetHeight,
            $sourceWidth,
            $sourceHeight
        );

        $directory = $this->projectDir . '/public/uploads/editor';

        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            imagedestroy($source);
            imagedestroy($target);

            throw new DomainException('Не удалось создать каталог для изображений.');
        }

        $extension = self::EXTENSIONS[$imageInfo[2]];
        $filename = bin2hex(random_bytes(12)) . '.' . $extension;
        $absolutePath = $directory . '/' . $filename;

        $saved = match ($imageInfo[2]) {
            IMAGETYPE_JPEG => imagejpeg($target, $absolutePath, 85),
            IMAGETYPE_PNG => imagepng($target, $absolutePath, 6),
            IMAGETYPE_WEBP => imagewebp($target, $absolutePath, 85),
        };

        imagedestroy($source);
        imagedestroy($target);

        if (!$saved) {
            throw new DomainException('Не удалось сохранить изображение.');
        }

        return 'uploads/editor/' . $filename;
    }

    private function scopeDirectory(string $scope): string
    {
        if (!isset(self::SCOPES[$scope])) {
            throw new DomainException('Неизвестный раздел медиатеки.');
        }

        return $this->projectDir . '/public/' . self::SCOPES[$scope];
    }

    private function isAllowedExtension(string $extension): bool
    {
        return in_array(strtolower($extension), ['jpg', 'jpeg', 'png', 'webp'], true);
    }
}
