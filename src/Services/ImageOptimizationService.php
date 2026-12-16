<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;

/**
 * Кодирует изображения GD с подбором качества под целевой лимит веса.
 *
 * Для JPEG и WebP качество снижается ступенями 85 → 40. PNG сначала
 * сжимается максимальным уровнем; если файл всё ещё больше лимита,
 * он перекодируется в WebP (с сохранением прозрачности), когда это
 * даёт меньший размер.
 */
final class ImageOptimizationService
{
    public const int COVER_MAX_OUTPUT_BYTES = 512 * 1024;
    public const int EDITOR_MAX_OUTPUT_BYTES = 1024 * 1024;

    private const int PNG_COMPRESSION_LEVEL = 9;

    /** @var list<int> */
    private const array QUALITY_STEPS = [85, 78, 70, 62, 54, 46, 40];

    /**
     * @return array{type: int, extension: string, bytes: string, quality: int|null}
     *
     * @throws DomainException
     */
    public function encode(\GdImage $image, int $sourceType, int $maxBytes): array
    {
        if ($maxBytes < 1) {
            throw new DomainException('Некорректный лимит размера изображения.');
        }

        return match ($sourceType) {
            IMAGETYPE_JPEG => $this->encodeLossy($image, IMAGETYPE_JPEG, 'jpg', $maxBytes),
            IMAGETYPE_WEBP => $this->encodeLossy($image, IMAGETYPE_WEBP, 'webp', $maxBytes),
            IMAGETYPE_PNG => $this->encodePng($image, $maxBytes),
            default => throw new DomainException('Поддерживаются изображения JPEG, PNG и WebP.'),
        };
    }

    /**
     * @return array{type: int, extension: string, bytes: string, quality: int|null}
     *
     * @throws DomainException
     */
    private function encodeLossy(\GdImage $image, int $type, string $extension, int $maxBytes): array
    {
        $encoded = null;

        foreach (self::QUALITY_STEPS as $quality) {
            $bytes = $this->render($image, $type, $quality);
            $encoded = [
                'type' => $type,
                'extension' => $extension,
                'bytes' => $bytes,
                'quality' => $quality,
            ];

            if (strlen($bytes) <= $maxBytes) {
                break;
            }
        }

        return $encoded;
    }

    /**
     * @return array{type: int, extension: string, bytes: string, quality: int|null}
     *
     * @throws DomainException
     */
    private function encodePng(\GdImage $image, int $maxBytes): array
    {
        $pngBytes = $this->render($image, IMAGETYPE_PNG, 0);

        if (strlen($pngBytes) <= $maxBytes) {
            return [
                'type' => IMAGETYPE_PNG,
                'extension' => 'png',
                'bytes' => $pngBytes,
                'quality' => null,
            ];
        }

        $webp = $this->encodeLossy($image, IMAGETYPE_WEBP, 'webp', $maxBytes);

        if (strlen($webp['bytes']) < strlen($pngBytes)) {
            return $webp;
        }

        return [
            'type' => IMAGETYPE_PNG,
            'extension' => 'png',
            'bytes' => $pngBytes,
            'quality' => null,
        ];
    }

    /**
     * @throws DomainException
     */
    private function render(\GdImage $image, int $type, int $quality): string
    {
        if (!ob_start()) {
            throw new DomainException('Не удалось сохранить изображение.');
        }

        try {
            $saved = match ($type) {
                IMAGETYPE_JPEG => imagejpeg($image, null, $quality),
                IMAGETYPE_PNG => imagepng($image, null, self::PNG_COMPRESSION_LEVEL),
                IMAGETYPE_WEBP => imagewebp($image, null, $quality),
                default => false,
            };
        } catch (\Throwable $exception) {
            ob_end_clean();

            throw new DomainException('Не удалось сохранить изображение.', 0, $exception);
        }

        $bytes = ob_get_clean();

        if (!$saved || !is_string($bytes) || $bytes === '') {
            throw new DomainException('Не удалось сохранить изображение.');
        }

        return $bytes;
    }
}
