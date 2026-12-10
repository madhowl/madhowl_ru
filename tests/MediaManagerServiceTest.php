<?php

declare(strict_types=1);

namespace Tests;

use App\Services\CoverImageService;
use App\Services\MediaManagerService;
use DomainException;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;

final class MediaManagerServiceTest extends TestCase
{
    private string $projectDir;
    private MediaManagerService $service;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-media-' . bin2hex(random_bytes(6));
        $coverService = new CoverImageService($this->projectDir);
        $this->service = new MediaManagerService($this->projectDir, $coverService);
    }

    protected function tearDown(): void
    {
        foreach (['public/images/posts', 'public/uploads/editor'] as $directory) {
            foreach (glob($this->projectDir . '/' . $directory . '/*') ?: [] as $file) {
                @unlink($file);
            }

            @rmdir($this->projectDir . '/' . $directory);
        }

        @rmdir($this->projectDir . '/public/uploads');
        @rmdir($this->projectDir . '/public/images');
        @rmdir($this->projectDir . '/public');

        foreach (glob($this->projectDir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->projectDir);
    }

    public function testEditorImageIsResizedAndListed(): void
    {
        $source = $this->image('source.png', 2400, 1200, 'png');
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'source.png', 'image/png');

        $item = $this->service->upload('editor', $file);

        self::assertStringStartsWith('uploads/editor/', $item['path']);
        self::assertSame(1920, $item['width']);
        self::assertSame(960, $item['height']);

        $absolute = $this->projectDir . '/public/' . $item['path'];
        self::assertFileExists($absolute);

        $items = $this->service->list('editor');

        self::assertCount(1, $items);
        self::assertSame($item['path'], $items[0]['path']);
    }

    public function testCoverUploadUsesCoverCrop(): void
    {
        $source = $this->image('cover.png', 800, 600, 'png');
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'cover.png', 'image/png');

        $item = $this->service->upload('covers', $file);

        self::assertStringStartsWith('images/posts/', $item['path']);
        self::assertSame(1360, $item['width']);
        self::assertSame(480, $item['height']);
        self::assertFileExists($this->projectDir . '/public/' . $item['path']);
    }

    public function testInvalidScopeIsRejected(): void
    {
        $this->expectException(DomainException::class);

        $this->service->list('other');
    }

    public function testNonImageIsRejectedForEditor(): void
    {
        $source = $this->projectDir . '/note.txt';
        @mkdir($this->projectDir, 0o775, true);
        file_put_contents($source, 'not an image');
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'note.txt', 'text/plain');

        $this->expectException(DomainException::class);

        $this->service->upload('editor', $file);
    }

    public function testOversizedEditorImageIsRejected(): void
    {
        $source = $this->image('big.png', 20, 20, 'png');
        $file = new UploadedFile($source, 6 * 1024 * 1024, UPLOAD_ERR_OK, 'big.png', 'image/png');

        $this->expectException(DomainException::class);

        $this->service->upload('editor', $file);
    }

    public function testNonImageFilesAreNotListed(): void
    {
        $source = $this->image('ok.png', 40, 30, 'png');
        @mkdir($this->projectDir . '/public/uploads/editor', 0o775, true);
        copy($source, $this->projectDir . '/public/uploads/editor/ok.png');
        file_put_contents($this->projectDir . '/public/uploads/editor/note.txt', 'note');

        $items = $this->service->list('editor');

        self::assertCount(1, $items);
        self::assertSame('ok.png', $items[0]['name']);
    }

    public function testCoverPathTraversalIsRejected(): void
    {
        self::assertNull($this->service->normalizeCoverPath('../cover.jpg'));
        self::assertNull($this->service->normalizeCoverPath('images/posts/../cover.jpg'));
        self::assertNull($this->service->normalizeCoverPath('/images/posts/cover.jpg'));
        self::assertNull($this->service->normalizeCoverPath('images/posts/cover.php'));
    }

    private function image(string $name, int $width, int $height, string $format): string
    {
        @mkdir($this->projectDir, 0o775, true);
        $path = $this->projectDir . '/' . $name;
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 200));

        if ($format === 'png') {
            imagepng($image, $path);
        } else {
            imagejpeg($image, $path);
        }

        imagedestroy($image);

        return $path;
    }
}
