<?php

declare(strict_types=1);

namespace Tests;

use App\Services\ImageOptimizationService;
use DomainException;
use PHPUnit\Framework\TestCase;

final class ImageOptimizationServiceTest extends TestCase
{
    private ImageOptimizationService $service;

    protected function setUp(): void
    {
        $this->service = new ImageOptimizationService();
    }

    public function testJpegQualityStepsDownToFitLimit(): void
    {
        $result = $this->service->encode($this->noisyImage(320, 240), IMAGETYPE_JPEG, 50_000);

        self::assertSame(IMAGETYPE_JPEG, $result['type']);
        self::assertSame('jpg', $result['extension']);
        self::assertIsInt($result['quality']);
        self::assertLessThan(85, $result['quality']);
        self::assertLessThanOrEqual(50_000, strlen($result['bytes']));

        $size = getimagesizefromstring($result['bytes']);
        self::assertIsArray($size);
        self::assertSame(320, $size[0]);
        self::assertSame(240, $size[1]);
        self::assertSame(IMAGETYPE_JPEG, $size[2]);
    }

    public function testWebpQualityStepsDownToFitLimit(): void
    {
        $result = $this->service->encode($this->noisyImage(320, 240), IMAGETYPE_WEBP, 50_000);

        self::assertSame(IMAGETYPE_WEBP, $result['type']);
        self::assertSame('webp', $result['extension']);
        self::assertIsInt($result['quality']);
        self::assertLessThan(85, $result['quality']);
        self::assertLessThanOrEqual(50_000, strlen($result['bytes']));

        $size = getimagesizefromstring($result['bytes']);
        self::assertIsArray($size);
        self::assertSame(IMAGETYPE_WEBP, $size[2]);
    }

    public function testSmallPngStaysPngWithMaximumCompression(): void
    {
        $result = $this->service->encode($this->noisyImage(320, 240), IMAGETYPE_PNG, 500_000);

        self::assertSame(IMAGETYPE_PNG, $result['type']);
        self::assertSame('png', $result['extension']);
        self::assertNull($result['quality']);
        self::assertLessThanOrEqual(500_000, strlen($result['bytes']));

        $size = getimagesizefromstring($result['bytes']);
        self::assertIsArray($size);
        self::assertSame(IMAGETYPE_PNG, $size[2]);
    }

    public function testLargePngIsReencodedAsWebp(): void
    {
        $result = $this->service->encode($this->noisyImage(320, 240), IMAGETYPE_PNG, 70_000);

        self::assertSame(IMAGETYPE_WEBP, $result['type']);
        self::assertSame('webp', $result['extension']);
        self::assertIsInt($result['quality']);
        self::assertLessThanOrEqual(70_000, strlen($result['bytes']));

        $size = getimagesizefromstring($result['bytes']);
        self::assertIsArray($size);
        self::assertSame(320, $size[0]);
        self::assertSame(240, $size[1]);
        self::assertSame(IMAGETYPE_WEBP, $size[2]);
    }

    public function testTransparentPngKeepsAlphaWhenConvertedToWebp(): void
    {
        $image = imagecreatetruecolor(120, 120);
        self::assertNotFalse($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        self::assertNotFalse($transparent);
        imagefilledrectangle($image, 0, 0, 120, 120, $transparent);

        $seed = 42;

        for ($y = 10; $y < 110; ++$y) {
            for ($x = 10; $x < 110; ++$x) {
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $red = ($seed >> 16) & 255;
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $green = ($seed >> 16) & 255;
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $blue = ($seed >> 16) & 255;
                imagesetpixel($image, $x, $y, ($red << 16) | ($green << 8) | $blue);
            }
        }

        $result = $this->service->encode($image, IMAGETYPE_PNG, 20_000);
        imagedestroy($image);

        self::assertSame(IMAGETYPE_WEBP, $result['type']);

        $decoded = @imagecreatefromstring($result['bytes']);
        self::assertInstanceOf(\GdImage::class, $decoded);

        $corner = imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0));
        $center = imagecolorsforindex($decoded, imagecolorat($decoded, 60, 60));
        imagedestroy($decoded);

        self::assertGreaterThan(120, $corner['alpha']);
        self::assertSame(0, $center['alpha']);
    }

    public function testInvalidFormatAndLimitAreRejected(): void
    {
        $image = imagecreatetruecolor(10, 10);
        self::assertNotFalse($image);

        try {
            $this->service->encode($image, IMAGETYPE_GIF, 100_000);
            self::fail('Ожидалось исключение для неподдерживаемого формата.');
        } catch (DomainException $exception) {
            self::assertSame('Поддерживаются изображения JPEG, PNG и WebP.', $exception->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->service->encode($image, IMAGETYPE_JPEG, 0);
    }

    private function noisyImage(int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        $seed = 12345;

        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $red = ($seed >> 16) & 255;
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $green = ($seed >> 16) & 255;
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $blue = ($seed >> 16) & 255;
                imagesetpixel($image, $x, $y, ($red << 16) | ($green << 8) | $blue);
            }
        }

        return $image;
    }
}
