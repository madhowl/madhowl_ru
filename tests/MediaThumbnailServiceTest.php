<?php

declare(strict_types=1);

namespace Tests;

use App\Services\MediaThumbnailService;
use PHPUnit\Framework\TestCase;

final class MediaThumbnailServiceTest extends TestCase
{
    private string $projectDir;
    private MediaThumbnailService $service;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-thumbs-' . bin2hex(random_bytes(6));
        $this->service = new MediaThumbnailService($this->projectDir);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
    }

    public function testGeneratesBaseAndRetinaThumbnails(): void
    {
        $path = $this->image('images/posts/hero.jpg', 1600, 800);

        $thumbs = $this->service->ensureAll('covers', $path);

        self::assertSame('uploads/thumbs/covers/hero.jpg.webp', $thumbs['base']);
        self::assertSame('uploads/thumbs/covers/hero.jpg@2x.webp', $thumbs['retina']);
        self::assertGreaterThan(0, $thumbs['version']);
        self::assertSame([480, 240], $this->dimensions($thumbs['base']));
        self::assertSame([960, 480], $this->dimensions($thumbs['retina']));
    }

    public function testNarrowImageGetsOnlyBaseThumbnail(): void
    {
        $path = $this->image('uploads/editor/narrow.png', 700, 350, 'png');

        $thumbs = $this->service->ensureAll('editor', $path);

        self::assertNotNull($thumbs['base']);
        self::assertNull($thumbs['retina']);
        self::assertSame([480, 240], $this->dimensions($thumbs['base']));
        self::assertFileDoesNotExist($this->projectDir . '/public/uploads/thumbs/editor/narrow.png@2x.webp');
    }

    public function testSmallImageFallsBackToOriginal(): void
    {
        $path = $this->image('images/posts/small.jpg', 400, 300);

        $thumbs = $this->service->ensureAll('covers', $path);

        self::assertNull($thumbs['base']);
        self::assertNull($thumbs['retina']);
    }

    public function testThumbnailsAreRegeneratedWhenSourceIsNewer(): void
    {
        $path = $this->image('uploads/editor/photo.png', 1200, 600, 'png');
        $thumbs = $this->service->ensureAll('editor', $path);
        self::assertNotNull($thumbs['base']);
        self::assertNotNull($thumbs['retina']);

        $base = $this->projectDir . '/public/' . $thumbs['base'];
        $retina = $this->projectDir . '/public/' . $thumbs['retina'];
        $oldTime = time() - 3600;
        touch($base, $oldTime);
        touch($retina, $oldTime);
        touch($this->projectDir . '/public/' . $path, time());

        $regenerated = $this->service->ensureAll('editor', $path);

        self::assertSame($thumbs['base'], $regenerated['base']);
        self::assertSame($thumbs['retina'], $regenerated['retina']);
        self::assertGreaterThan($oldTime, (int) filemtime($base));
        self::assertGreaterThan($oldTime, (int) filemtime($retina));
    }

    public function testSmallerSourceRemovesStaleThumbnails(): void
    {
        $path = $this->image('images/posts/changing.jpg', 1600, 800);
        $thumbs = $this->service->ensureAll('covers', $path);
        self::assertNotNull($thumbs['base']);
        self::assertNotNull($thumbs['retina']);

        $this->image('images/posts/changing.jpg', 400, 300);

        $updated = $this->service->ensureAll('covers', $path);

        self::assertNull($updated['base']);
        self::assertNull($updated['retina']);
        self::assertFileDoesNotExist($this->projectDir . '/public/' . $thumbs['base']);
        self::assertFileDoesNotExist($this->projectDir . '/public/' . $thumbs['retina']);
    }

    public function testDeleteRemovesBothSizes(): void
    {
        $path = $this->image('images/posts/delete.jpg', 1600, 800);
        $thumbs = $this->service->ensureAll('covers', $path);
        self::assertNotNull($thumbs['base']);
        self::assertNotNull($thumbs['retina']);

        $this->service->delete('covers', $path);

        self::assertFileDoesNotExist($this->projectDir . '/public/' . $thumbs['base']);
        self::assertFileDoesNotExist($this->projectDir . '/public/' . $thumbs['retina']);
    }

    public function testPathOutsideScopeIsRejected(): void
    {
        self::assertSame(
            ['base' => null, 'retina' => null, 'version' => 0],
            $this->service->ensureAll('covers', 'images/posts/../secret.jpg')
        );
    }

    private function image(string $relative, int $width, int $height, string $format = 'jpeg'): string
    {
        $absolute = $this->projectDir . '/public/' . $relative;
        @mkdir(dirname($absolute), 0o775, true);
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 200));

        if ($format === 'png') {
            imagepng($image, $absolute);
        } else {
            imagejpeg($image, $absolute, 90);
        }

        imagedestroy($image);

        return $relative;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function dimensions(?string $relative): array
    {
        self::assertNotNull($relative);
        $info = getimagesize($this->projectDir . '/public/' . $relative);
        self::assertNotFalse($info);

        return [$info[0], $info[1]];
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($directory);
    }
}
