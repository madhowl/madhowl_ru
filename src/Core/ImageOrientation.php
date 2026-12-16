<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Применяет EXIF-ориентацию к GD-изображению.
 *
 * Orientation: 1 — норма, 2 — отражение по горизонтали, 3 — поворот 180°,
 * 4 — отражение по вертикали, 5–8 — поворот на 90°/270° с отражением или без.
 */
final class ImageOrientation
{
    /**
     * @return array{rotate: int, flip: 'horizontal'|'vertical'|null} rotate — градусы по часовой стрелке
     */
    public static function transform(int $orientation): array
    {
        return match ($orientation) {
            2 => ['rotate' => 0, 'flip' => 'horizontal'],
            3 => ['rotate' => 180, 'flip' => null],
            4 => ['rotate' => 0, 'flip' => 'vertical'],
            5 => ['rotate' => 90, 'flip' => 'horizontal'],
            6 => ['rotate' => 90, 'flip' => null],
            7 => ['rotate' => 270, 'flip' => 'horizontal'],
            8 => ['rotate' => 270, 'flip' => null],
            default => ['rotate' => 0, 'flip' => null],
        };
    }

    public static function apply(\GdImage $image, int $orientation): \GdImage
    {
        $transform = self::transform($orientation);

        if ($transform['rotate'] !== 0) {
            $background = imagecolorallocatealpha($image, 0, 0, 0, 127);
            $rotated = imagerotate(
                $image,
                -$transform['rotate'],
                $background === false ? 0 : $background
            );

            if ($rotated !== false) {
                imagedestroy($image);
                $image = $rotated;
            }
        }

        if ($transform['flip'] === 'horizontal') {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($transform['flip'] === 'vertical') {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        return $image;
    }
}
