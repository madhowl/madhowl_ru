<?php

declare(strict_types=1);

namespace Tests;

use App\Services\BookCoverService;
use DomainException;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;

final class BookCoverServiceTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-book-cover-' . bin2hex(random_bytes(6));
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

    public function testPortraitBookCoverIsCroppedAndSavedAsJpeg(): void
    {
        $source = $this->createImage(800, 600, 'source.png');
        $service = new BookCoverService($this->projectDir);
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'cover.png', 'image/png');

        $path = $service->store($file);

        self::assertNotNull($path);
        self::assertMatchesRegularExpression('#^images/posts/books/[a-f0-9]{24}\\.jpg$#', $path);

        $absolute = $this->projectDir . '/public/' . $path;
        self::assertFileExists($absolute);

        $size = getimagesize($absolute);
        self::assertNotFalse($size);
        self::assertSame(600, $size[0]);
        self::assertSame(900, $size[1]);
        self::assertSame(IMAGETYPE_JPEG, $size[2]);
        self::assertLessThanOrEqual(512 * 1024, (int) filesize($absolute));

        $service->delete($path);
        self::assertFileDoesNotExist($absolute);
    }

    public function testDeleteIgnoresForeignPaths(): void
    {
        $service = new BookCoverService($this->projectDir);
        $service->delete(null);
        $service->delete('images/posts/other.jpg');
        $service->delete('images/posts/books/../../outside.jpg');

        self::assertDirectoryDoesNotExist($this->projectDir . '/public');
    }

    public function testNonImageAndTooLargeImageAreRejected(): void
    {
        $note = $this->projectDir . '/note.txt';
        @mkdir($this->projectDir, 0o775, true);
        file_put_contents($note, 'not an image');

        $service = new BookCoverService($this->projectDir);

        try {
            $service->store(new UploadedFile($note, (int) filesize($note), UPLOAD_ERR_OK, 'note.txt', 'text/plain'));
            self::fail('Ожидалось исключение для не-изображения.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('JPEG, PNG и WebP', $exception->getMessage());
        }

        $huge = $this->createImage(12_001, 1, 'huge.png');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Изображение слишком большое по размерам.');

        $service->store(new UploadedFile($huge, (int) filesize($huge), UPLOAD_ERR_OK, 'huge.png', 'image/png'));
    }

    public function testOversizedFileIsRejected(): void
    {
        $file = $this->projectDir . '/big.jpg';
        @mkdir($this->projectDir, 0o775, true);
        file_put_contents($file, str_repeat('a', 2 * 1024 * 1024 + 1));

        $service = new BookCoverService($this->projectDir);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Размер обложки не должен превышать 2 МБ.');

        $service->store(new UploadedFile($file, (int) filesize($file), UPLOAD_ERR_OK, 'big.jpg', 'image/jpeg'));
    }

    public function testMissingFileReturnsNull(): void
    {
        $service = new BookCoverService($this->projectDir);

        self::assertNull($service->store(null));
    }

    private function createImage(int $width, int $height, string $filename): string
    {
        @mkdir($this->projectDir, 0o775, true);
        $path = $this->projectDir . '/' . $filename;
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 90, 180));
        imagepng($image, $path);
        imagedestroy($image);

        return $path;
    }
}
