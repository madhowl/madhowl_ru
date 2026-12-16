<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Psr\Http\Message\UploadedFileInterface;

final class CoverImageService
{
    private const int WIDTH = 1360;
    private const int HEIGHT = 480;
    private const int MAX_BYTES = 2 * 1024 * 1024;
    private const int MAX_DIMENSION = 12_000;
    private const int MAX_PIXELS = 40_000_000;

    public function __construct(
        private readonly string $projectDir,
        private readonly ?MediaThumbnailService $thumbnailService = null,
        private readonly ?ImageOptimizationService $imageOptimizationService = null,
    ) {}

    /**
     * @throws DomainException
     */
    public function store(?UploadedFileInterface $file, string $subdirectory = ''): ?string
    {
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return null;
        }

        $subdirectory = $this->normalizeSubdirectory($subdirectory);

        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new DomainException('Не удалось загрузить обложку (код ошибки: ' . $file->getError() . ').');
        }

        $size = $file->getSize();

        if ($size !== null && $size > self::MAX_BYTES) {
            throw new DomainException('Размер обложки не должен превышать 2 МБ.');
        }

        $stream = $file->getStream();
        $stream->rewind();
        $contents = $stream->getContents();

        if ($contents === '') {
            throw new DomainException('Файл обложки пуст.');
        }

        if (strlen($contents) > self::MAX_BYTES) {
            throw new DomainException('Размер обложки не должен превышать 2 МБ.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        $imageInfo = @getimagesizefromstring($contents);
        $allowedTypes = [
            'image/jpeg' => IMAGETYPE_JPEG,
            'image/png' => IMAGETYPE_PNG,
            'image/webp' => IMAGETYPE_WEBP,
        ];

        if (
            $imageInfo === false
            || !is_string($mime)
            || !isset($allowedTypes[$mime])
            || $imageInfo[2] !== $allowedTypes[$mime]
        ) {
            throw new DomainException('Поддерживаются изображения JPEG, PNG и WebP.');
        }

        $sourceWidth = (int) $imageInfo[0];
        $sourceHeight = (int) $imageInfo[1];

        if (
            $sourceWidth > self::MAX_DIMENSION
            || $sourceHeight > self::MAX_DIMENSION
            || $sourceWidth * $sourceHeight > self::MAX_PIXELS
        ) {
            throw new DomainException('Изображение слишком большое по размерам.');
        }

        $source = @imagecreatefromstring($contents);

        if ($source === false) {
            throw new DomainException('Поддерживаются изображения JPEG, PNG и WebP.');
        }

        $target = imagecreatetruecolor(self::WIDTH, self::HEIGHT);

        if ($target === false) {
            imagedestroy($source);

            throw new DomainException('Не удалось подготовить изображение.');
        }

        $white = imagecolorallocate($target, 255, 255, 255);

        if ($white !== false) {
            imagefill($target, 0, 0, $white);
        }

        $scale = max(self::WIDTH / $sourceWidth, self::HEIGHT / $sourceHeight);
        $scaledWidth = (int) ceil($sourceWidth * $scale);
        $scaledHeight = (int) ceil($sourceHeight * $scale);
        $offsetX = (int) floor((self::WIDTH - $scaledWidth) / 2);
        $offsetY = (int) floor((self::HEIGHT - $scaledHeight) / 2);

        imagecopyresampled(
            $target,
            $source,
            $offsetX,
            $offsetY,
            0,
            0,
            $scaledWidth,
            $scaledHeight,
            $sourceWidth,
            $sourceHeight
        );

        $optimizer = $this->imageOptimizationService ?? new ImageOptimizationService();
        $encoded = $optimizer->encode(
            $target,
            IMAGETYPE_JPEG,
            ImageOptimizationService::COVER_MAX_OUTPUT_BYTES
        );

        imagedestroy($source);
        imagedestroy($target);

        $directory = $this->projectDir . '/public/images/posts'
            . ($subdirectory !== '' ? '/' . $subdirectory : '');

        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new DomainException('Не удалось создать каталог для обложек.');
        }

        $filename = bin2hex(random_bytes(12)) . '.jpg';
        $absolutePath = $directory . '/' . $filename;

        if (@file_put_contents($absolutePath, $encoded['bytes']) === false) {
            throw new DomainException('Не удалось сохранить обложку.');
        }

        return 'images/posts/' . ($subdirectory !== '' ? $subdirectory . '/' : '') . $filename;
    }

    /**
     * @throws DomainException
     */
    private function normalizeSubdirectory(string $subdirectory): string
    {
        $subdirectory = trim($subdirectory);

        if ($subdirectory === '') {
            return '';
        }

        if (str_contains($subdirectory, '\\') || str_contains($subdirectory, "\0") || str_starts_with($subdirectory, '/')) {
            throw new DomainException('Некорректная папка для обложки.');
        }

        $subdirectory = rtrim($subdirectory, '/');

        foreach (explode('/', $subdirectory) as $segment) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $segment) !== 1) {
                throw new DomainException('Некорректная папка для обложки.');
            }
        }

        return $subdirectory;
    }

    public function delete(?string $relativePath): void
    {
        if ($relativePath === null || !str_starts_with($relativePath, 'images/posts/')) {
            return;
        }

        $absolutePath = $this->projectDir . '/public/' . $relativePath;

        if (is_file($absolutePath)) {
            unlink($absolutePath);
        }

        $this->thumbnailService?->delete('covers', $relativePath);
    }
}
