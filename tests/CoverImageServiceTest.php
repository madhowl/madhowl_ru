<?php

declare(strict_types=1);

namespace Tests;

use App\Services\CoverImageService;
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
        $posts = $this->projectDir . '/public/images/posts';

        foreach (glob($posts . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($posts);
        @rmdir($this->projectDir . '/public/images');
        @rmdir($this->projectDir . '/public');

        foreach (glob($this->projectDir . '/*') ?: [] as $file) {
            @unlink($file);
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
