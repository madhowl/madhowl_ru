<?php

declare(strict_types=1);

namespace Tests;

use App\Services\CoverImageService;
use App\Services\ImageOptimizationService;
use App\Services\MediaManagerService;
use App\Services\MediaMetadataService;
use App\Services\MediaThumbnailService;
use App\Services\MediaTrashService;
use DomainException;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;

final class MediaTrashServiceTest extends TestCase
{
    private string $projectDir;
    private MediaThumbnailService $thumbnails;
    private MediaTrashService $trash;
    private MediaManagerService $service;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-trash-' . bin2hex(random_bytes(6));
        $this->thumbnails = new MediaThumbnailService($this->projectDir);
        $this->trash = new MediaTrashService($this->projectDir, $this->thumbnails);
        $coverService = new CoverImageService($this->projectDir, $this->thumbnails);
        $this->service = new MediaManagerService($this->projectDir, $coverService, $this->thumbnails, $this->trash, new MediaMetadataService($this->projectDir), new ImageOptimizationService());
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
    }

    public function testDeleteMovesFileToTrashWithMetaAndThumbnail(): void
    {
        $item = $this->uploadImage(1600, 800);
        $thumbs = $this->service->thumbnails('editor', $item['path']);
        self::assertNotNull($thumbs['base']);
        self::assertFileExists($this->projectDir . '/public/' . $thumbs['base']);
        $hash = md5_file($this->projectDir . '/public/' . $item['path']);

        $this->service->deleteFile('editor', $item['path']);

        self::assertFileDoesNotExist($this->projectDir . '/public/' . $item['path']);
        self::assertFileDoesNotExist($this->projectDir . '/public/' . $thumbs['base']);
        self::assertSame([], $this->service->list('editor'));

        $items = $this->service->trashItems();
        self::assertCount(1, $items);
        $entry = $items[0];
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $entry['id']);
        self::assertSame('editor', $entry['scope']);
        self::assertSame($item['path'], $entry['path']);
        self::assertSame($item['name'], $entry['name']);
        self::assertSame(1600, $entry['width']);
        self::assertSame(800, $entry['height']);
        self::assertTrue($entry['has_thumb']);
        self::assertSame($entry['deleted_at'] + MediaTrashService::TTL_SECONDS, $entry['expires_at']);

        $directory = $this->projectDir . '/storage/trash/media/' . $entry['id'];
        self::assertFileExists($directory . '/meta.json');
        self::assertFileExists($directory . '/thumb.webp');
        self::assertFileExists($directory . '/original.png');
        self::assertSame($hash, md5_file($directory . '/original.png'));

        $meta = json_decode((string) file_get_contents($directory . '/meta.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($entry['id'], $meta['id']);
        self::assertSame($item['path'], $meta['path']);
        self::assertSame('original.png', $meta['stored']);

        $thumbPath = $this->service->trashThumbnailPath($entry['id']);
        self::assertNotNull($thumbPath);
        self::assertSame([480, 240], array_slice(getimagesize($thumbPath) ?: [], 0, 2));
    }

    public function testSmallImageGetsFullSizeTrashThumbnail(): void
    {
        $path = $this->placeFile('uploads/editor', 'small.png', 40, 30);

        $this->service->deleteFile('editor', $path);

        $items = $this->service->trashItems();
        self::assertCount(1, $items);
        self::assertTrue($items[0]['has_thumb']);

        $thumbPath = $this->service->trashThumbnailPath($items[0]['id']);
        self::assertNotNull($thumbPath);
        self::assertSame([40, 30], array_slice(getimagesize($thumbPath) ?: [], 0, 2));
    }

    public function testRestoreReturnsFileToOriginalPath(): void
    {
        $item = $this->uploadImage(1600, 800);
        $originalHash = md5_file($this->projectDir . '/public/' . $item['path']);
        $this->service->deleteFile('editor', $item['path']);
        $id = $this->service->trashItems()[0]['id'];

        $result = $this->service->restoreFromTrash($id);

        self::assertFalse($result['renamed']);
        self::assertSame($item['path'], $result['new_path']);
        self::assertSame($item['name'], $result['item']['name']);
        self::assertFileExists($this->projectDir . '/public/' . $item['path']);
        self::assertSame($originalHash, md5_file($this->projectDir . '/public/' . $item['path']));
        self::assertSame([], $this->service->trashItems());
        self::assertDirectoryDoesNotExist($this->projectDir . '/storage/trash/media/' . $id);
        self::assertCount(1, $this->service->list('editor'));
    }

    public function testRestoreAddsSuffixWhenNameIsTaken(): void
    {
        $path = $this->placeFile('uploads/editor', 'photo.png', 40, 30);
        $this->service->deleteFile('editor', $path);
        $id = $this->service->trashItems()[0]['id'];
        $this->placeFile('uploads/editor', 'photo.png', 40, 30);

        $first = $this->service->restoreFromTrash($id);

        self::assertTrue($first['renamed']);
        self::assertSame('uploads/editor/photo-restored-1.png', $first['new_path']);
        self::assertSame('photo-restored-1.png', $first['item']['name']);
        self::assertFileExists($this->projectDir . '/public/uploads/editor/photo-restored-1.png');

        $path = $this->placeFile('uploads/editor', 'second.png', 40, 30);
        $this->service->deleteFile('editor', $path);
        $id = $this->service->trashItems()[0]['id'];
        $this->placeFile('uploads/editor', 'second.png', 40, 30);
        $this->placeFile('uploads/editor', 'second-restored-1.png', 40, 30);

        $second = $this->service->restoreFromTrash($id);

        self::assertTrue($second['renamed']);
        self::assertSame('uploads/editor/second-restored-2.png', $second['new_path']);
        self::assertFileExists($this->projectDir . '/public/uploads/editor/second-restored-2.png');
    }

    public function testRestoreRecreatesMissingFolder(): void
    {
        $this->service->createFolder('editor', '', 'archive');
        $path = $this->placeFile('uploads/editor/archive', 'nested.png', 40, 30);
        $this->service->deleteFile('editor', $path);
        $id = $this->service->trashItems()[0]['id'];
        $this->service->deleteFolder('editor', 'archive');
        self::assertDirectoryDoesNotExist($this->projectDir . '/public/uploads/editor/archive');

        $result = $this->service->restoreFromTrash($id);

        self::assertSame($path, $result['new_path']);
        self::assertDirectoryExists($this->projectDir . '/public/uploads/editor/archive');
        self::assertFileExists($this->projectDir . '/public/uploads/editor/archive/nested.png');
        self::assertSame([], $this->service->trashItems());
    }

    public function testTrashItemsCanBeDeletedPermanentlyAndEmptied(): void
    {
        $first = $this->placeFile('uploads/editor', 'one.png', 40, 30);
        $second = $this->placeFile('uploads/editor', 'two.png', 40, 30);
        $this->service->deleteFile('editor', $first);
        $this->service->deleteFile('editor', $second);
        $items = $this->service->trashItems();
        self::assertCount(2, $items);

        $this->service->deleteTrashItem($items[0]['id']);

        self::assertDirectoryDoesNotExist($this->projectDir . '/storage/trash/media/' . $items[0]['id']);
        self::assertCount(1, $this->service->trashItems());

        self::assertSame(1, $this->service->emptyTrash());
        self::assertSame([], $this->service->trashItems());
        $this->assertDomainError(fn() => $this->service->deleteTrashItem($items[0]['id']));
    }

    public function testFoldersAreDeletedImmediatelyWithoutTrash(): void
    {
        $this->service->createFolder('editor', '', 'empty');
        $this->service->deleteFolder('editor', 'empty');

        self::assertDirectoryDoesNotExist($this->projectDir . '/public/uploads/editor/empty');
        self::assertSame([], $this->service->trashItems());
    }

    public function testPurgeExpiredRespectsTtlAndDryRun(): void
    {
        $oldPath = $this->placeFile('uploads/editor', 'old.png', 40, 30);
        $freshPath = $this->placeFile('uploads/editor', 'fresh.png', 40, 30);
        $this->service->deleteFile('editor', $oldPath);
        $this->service->deleteFile('editor', $freshPath);
        $items = $this->service->trashItems();
        $old = $items[0]['path'] === $oldPath ? $items[0] : $items[1];
        $fresh = $items[0]['path'] === $oldPath ? $items[1] : $items[0];
        $metaPath = $this->projectDir . '/storage/trash/media/' . $old['id'] . '/meta.json';
        $meta = json_decode((string) file_get_contents($metaPath), true, 512, JSON_THROW_ON_ERROR);
        $meta['deleted_at'] = 1_000_000;
        $meta['expires_at'] = 1_000_000 + MediaTrashService::TTL_SECONDS;
        file_put_contents($metaPath, json_encode($meta, JSON_THROW_ON_ERROR));

        $now = 1_000_000 + MediaTrashService::TTL_SECONDS + 1;
        $expired = $this->trash->purgeExpired(true, $now);

        self::assertSame([$old['id']], $expired);
        self::assertDirectoryExists($this->projectDir . '/storage/trash/media/' . $old['id']);

        $expired = $this->trash->purgeExpired(false, $now);

        self::assertSame([$old['id']], $expired);
        self::assertDirectoryDoesNotExist($this->projectDir . '/storage/trash/media/' . $old['id']);
        self::assertDirectoryExists($this->projectDir . '/storage/trash/media/' . $fresh['id']);
        self::assertCount(1, $this->service->trashItems());
    }

    public function testInvalidTrashIdsAreRejected(): void
    {
        $this->assertDomainError(fn() => $this->service->restoreFromTrash('../escape'));
        $this->assertDomainError(fn() => $this->service->deleteTrashItem('not-an-id'));
        $this->assertDomainError(fn() => $this->service->restoreFromTrash(str_repeat('a', 32)));
        self::assertNull($this->service->trashThumbnailPath('../escape'));
        self::assertNull($this->service->trashThumbnailPath(str_repeat('b', 32)));
    }

    public function testTrashPreservesMetadataAndRestoresItForRenamedFile(): void
    {
        $path = $this->placeFile('uploads/editor', 'photo.png', 40, 30);
        $this->service->updateMetadata('editor', $path, 'Пейзаж', 'Вид на горы');
        $this->service->deleteFile('editor', $path);
        $id = $this->service->trashItems()[0]['id'];
        $metaPath = $this->projectDir . '/storage/trash/media/' . $id . '/meta.json';
        $meta = json_decode((string) file_get_contents($metaPath), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('Пейзаж', $meta['alt']);
        self::assertSame('Вид на горы', $meta['caption']);

        $this->placeFile('uploads/editor', 'photo.png', 40, 30);
        $restored = $this->service->restoreFromTrash($id);

        self::assertTrue($restored['renamed']);
        self::assertSame('uploads/editor/photo-restored-1.png', $restored['new_path']);
        self::assertSame(
            ['alt' => 'Пейзаж', 'caption' => 'Вид на горы'],
            $this->service->metadata('editor', 'uploads/editor/photo-restored-1.png')
        );
    }

    /**
     * @return array{name: string, path: string, size: int, width: int, height: int, modified_at: string}
     */
    private function uploadImage(int $width, int $height): array
    {
        $source = $this->image('upload-' . bin2hex(random_bytes(4)) . '.png', $width, $height);
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, basename($source), 'image/png');

        return $this->service->upload('editor', $file);
    }

    private function placeFile(string $directory, string $name, int $width, int $height): string
    {
        $source = $this->image('src-' . bin2hex(random_bytes(4)) . '.png', $width, $height);
        $absolute = $this->projectDir . '/public/' . $directory;
        @mkdir($absolute, 0o775, true);
        copy($source, $absolute . '/' . $name);

        return $directory . '/' . $name;
    }

    private function image(string $name, int $width, int $height): string
    {
        @mkdir($this->projectDir, 0o775, true);
        $path = $this->projectDir . '/' . $name;
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 200));
        imagepng($image, $path);
        imagedestroy($image);

        return $path;
    }

    private function assertDomainError(callable $callback): void
    {
        try {
            $callback();
        } catch (DomainException) {
            self::addToAssertionCount(1);

            return;
        }

        self::fail('Ожидалось исключение DomainException.');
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
