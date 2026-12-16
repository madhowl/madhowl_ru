<?php

declare(strict_types=1);

namespace Tests;

use App\Core\ImageOrientation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageOrientationTest extends TestCase
{
    /**
     * @return array<string, array{int, int, 'horizontal'|'vertical'|null}>
     */
    public static function orientationProvider(): array
    {
        return [
            'normal' => [1, 0, null],
            'mirror horizontal' => [2, 0, 'horizontal'],
            'rotate 180' => [3, 180, null],
            'mirror vertical' => [4, 0, 'vertical'],
            'transpose' => [5, 90, 'horizontal'],
            'rotate 90' => [6, 90, null],
            'transverse' => [7, 270, 'horizontal'],
            'rotate 270' => [8, 270, null],
            'unknown falls back to normal' => [99, 0, null],
        ];
    }

    #[DataProvider('orientationProvider')]
    public function testTransformMapsExifOrientation(int $orientation, int $rotate, ?string $flip): void
    {
        self::assertSame(
            ['rotate' => $rotate, 'flip' => $flip],
            ImageOrientation::transform($orientation)
        );
    }

    public function testApplyRotatesClockwise(): void
    {
        $image = $this->image();

        $rotated = ImageOrientation::apply($image, 6);

        self::assertSame(1, imagesx($rotated));
        self::assertSame(2, imagesy($rotated));
        self::assertSame([255, 0, 0], $this->pixel($rotated, 0, 0));
        self::assertSame([0, 0, 255], $this->pixel($rotated, 0, 1));

        imagedestroy($rotated);
    }

    public function testApplyRotatesCounterClockwise(): void
    {
        $image = $this->image();

        $rotated = ImageOrientation::apply($image, 8);

        self::assertSame(1, imagesx($rotated));
        self::assertSame(2, imagesy($rotated));
        self::assertSame([0, 0, 255], $this->pixel($rotated, 0, 0));
        self::assertSame([255, 0, 0], $this->pixel($rotated, 0, 1));

        imagedestroy($rotated);
    }

    public function testApplyMirrorsHorizontally(): void
    {
        $image = $this->image();

        $flipped = ImageOrientation::apply($image, 2);

        self::assertSame(2, imagesx($flipped));
        self::assertSame(1, imagesy($flipped));
        self::assertSame([0, 0, 255], $this->pixel($flipped, 0, 0));
        self::assertSame([255, 0, 0], $this->pixel($flipped, 1, 0));

        imagedestroy($flipped);
    }

    public function testApplyMirrorsVertically(): void
    {
        $image = imagecreatetruecolor(1, 2);
        self::assertNotFalse($image);
        imagesetpixel($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
        imagesetpixel($image, 0, 1, imagecolorallocate($image, 0, 0, 255));

        $flipped = ImageOrientation::apply($image, 4);

        self::assertSame(1, imagesx($flipped));
        self::assertSame(2, imagesy($flipped));
        self::assertSame([0, 0, 255], $this->pixel($flipped, 0, 0));
        self::assertSame([255, 0, 0], $this->pixel($flipped, 0, 1));

        imagedestroy($flipped);
    }

    private function image(): \GdImage
    {
        $image = imagecreatetruecolor(2, 1);
        self::assertNotFalse($image);
        imagesetpixel($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
        imagesetpixel($image, 1, 0, imagecolorallocate($image, 0, 0, 255));

        return $image;
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function pixel(\GdImage $image, int $x, int $y): array
    {
        $color = imagecolorat($image, $x, $y);
        self::assertNotFalse($color);
        $parts = imagecolorsforindex($image, $color);
        self::assertIsArray($parts);

        return [$parts['red'], $parts['green'], $parts['blue']];
    }
}
