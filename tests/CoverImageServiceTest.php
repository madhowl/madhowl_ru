<?php

declare(strict_types=1);

namespace Tests;

use App\Services\CoverImageService;
use App\Services\ImageOptimizationService;
use DomainException;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;

final class CoverImageServiceTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-cover-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->projectDir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->projectDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($this->projectDir);
    }

    public function testImageIsCroppedAndSavedAsJpeg(): void
    {
        $source = $this->projectDir . '/source.png';
        @mkdir($this->projectDir, 0o775, true);

        $image = imagecreatetruecolor(800, 600);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 200));
        imagepng($image, $source);
        imagedestroy($image);

        $service = new CoverImageService($this->projectDir);
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'cover.png', 'image/png');

        $path = $service->store($file);

        self::assertNotNull($path);
        self::assertStringStartsWith('images/posts/', $path);

        $absolute = $this->projectDir . '/public/' . $path;
        self::assertFileExists($absolute);

        $size = getimagesize($absolute);
        self::assertNotFalse($size);
        self::assertSame(1360, $size[0]);
        self::assertSame(480, $size[1]);
        self::assertSame(IMAGETYPE_JPEG, $size[2]);

        $service->delete($path);

        self::assertFileDoesNotExist($absolute);
    }

    public function testCoverIsSavedIntoSubdirectory(): void
    {
        $source = $this->projectDir . '/source.png';
        @mkdir($this->projectDir, 0o775, true);

        $image = imagecreatetruecolor(400, 300);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 200));
        imagepng($image, $source);
        imagedestroy($image);

        $service = new CoverImageService($this->projectDir);
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'cover.png', 'image/png');

        $path = $service->store($file, 'heroes/wide');

        self::assertNotNull($path);
        self::assertStringStartsWith('images/posts/heroes/wide/', $path);
        self::assertFileExists($this->projectDir . '/public/' . $path);

        $service->delete($path);

        self::assertFileDoesNotExist($this->projectDir . '/public/' . $path);
    }

    public function testTooLargeImageIsRejected(): void
    {
        $source = $this->projectDir . '/huge.png';
        @mkdir($this->projectDir, 0o775, true);

        $image = imagecreatetruecolor(12_001, 1);
        self::assertNotFalse($image);
        imagepng($image, $source);
        imagedestroy($image);

        $service = new CoverImageService($this->projectDir);
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'huge.png', 'image/png');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Изображение слишком большое по размерам.');

        $service->store($file);
    }

    public function testSubdirectoryTraversalIsRejected(): void
    {
        $source = $this->projectDir . '/source.png';
        @mkdir($this->projectDir, 0o775, true);

        $image = imagecreatetruecolor(100, 100);
        self::assertNotFalse($image);
        imagepng($image, $source);
        imagedestroy($image);

        $service = new CoverImageService($this->projectDir);
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'cover.png', 'image/png');

        $this->expectException(DomainException::class);

        $service->store($file, '../escape');
    }

    public function testNonImageIsRejected(): void
    {
        $source = $this->projectDir . '/note.txt';
        @mkdir($this->projectDir, 0o775, true);
        file_put_contents($source, 'not an image');
        $service = new CoverImageService($this->projectDir);
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'note.txt', 'text/plain');

        $this->expectException(DomainException::class);

        $service->store($file);
    }

    public function testOversizedContentsAreRejectedEvenIfReportedSizeIsSmall(): void
    {
        $source = $this->projectDir . '/valid.png';
        @mkdir($this->projectDir, 0o775, true);

        $image = imagecreatetruecolor(50, 50);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 200));
        imagepng($image, $source);
        imagedestroy($image);
        file_put_contents($source, (string) file_get_contents($source) . str_repeat("\0", 2 * 1024 * 1024));

        $service = new CoverImageService($this->projectDir);
        $file = new UploadedFile($source, 10, UPLOAD_ERR_OK, 'valid.png', 'image/png');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Размер обложки не должен превышать 2 МБ.');

        $service->store($file);
    }

    public function testOptimizedCoverFitsOutputLimit(): void
    {
        $source = $this->projectDir . '/noisy.png';
        @mkdir($this->projectDir, 0o775, true);
        $image = imagecreatetruecolor(800, 600);
        self::assertNotFalse($image);
        $seed = 12345;

        for ($y = 0; $y < 600; ++$y) {
            for ($x = 0; $x < 800; ++$x) {
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $red = ($seed >> 16) & 255;
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $green = ($seed >> 16) & 255;
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $blue = ($seed >> 16) & 255;
                imagesetpixel($image, $x, $y, ($red << 16) | ($green << 8) | $blue);
            }
        }

        imagepng($image, $source);
        imagedestroy($image);
        self::assertLessThanOrEqual(2 * 1024 * 1024, filesize($source));

        $service = new CoverImageService($this->projectDir, null, new ImageOptimizationService());
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'noisy.png', 'image/png');
        $path = $service->store($file);

        self::assertNotNull($path);
        $absolute = $this->projectDir . '/public/' . $path;
        self::assertFileExists($absolute);
        self::assertLessThanOrEqual(ImageOptimizationService::COVER_MAX_OUTPUT_BYTES, filesize($absolute));
        $size = getimagesize($absolute);
        self::assertIsArray($size);
        self::assertSame(1360, $size[0]);
        self::assertSame(480, $size[1]);
        self::assertSame(IMAGETYPE_JPEG, $size[2]);
    }

    public function testOversizedFileIsRejected(): void
    {
        $source = $this->projectDir . '/big.jpg';
        @mkdir($this->projectDir, 0o775, true);
        file_put_contents($source, 'x');

        $service = new CoverImageService($this->projectDir);
        $file = new UploadedFile($source, 3 * 1024 * 1024, UPLOAD_ERR_OK, 'big.jpg', 'image/jpeg');

        $this->expectException(DomainException::class);

        $service->store($file);
    }
}
