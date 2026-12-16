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

final class MediaManagerServiceTest extends TestCase
{
    private string $projectDir;
    private MediaManagerService $service;
    private MediaTrashService $trash;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-media-' . bin2hex(random_bytes(6));
        $thumbnails = new MediaThumbnailService($this->projectDir);
        $this->trash = new MediaTrashService($this->projectDir, $thumbnails);
        $coverService = new CoverImageService($this->projectDir, $thumbnails);
        $this->service = new MediaManagerService($this->projectDir, $coverService, $thumbnails, $this->trash, new MediaMetadataService($this->projectDir), new ImageOptimizationService());
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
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

    public function testLargeEditorPngIsRecompressedAsWebp(): void
    {
        $source = $this->noisyImageFile('noisy-source.png', 800, 600);
        self::assertGreaterThan(ImageOptimizationService::EDITOR_MAX_OUTPUT_BYTES, filesize($source));
        self::assertLessThanOrEqual(5 * 1024 * 1024, filesize($source));
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'noisy-source.png', 'image/png');

        $item = $this->service->upload('editor', $file);

        self::assertStringStartsWith('uploads/editor/', $item['path']);
        self::assertStringEndsWith('.webp', $item['path']);
        self::assertSame(800, $item['width']);
        self::assertSame(600, $item['height']);
        self::assertLessThanOrEqual(ImageOptimizationService::EDITOR_MAX_OUTPUT_BYTES, $item['size']);

        $absolute = $this->projectDir . '/public/' . $item['path'];
        self::assertFileExists($absolute);
        $size = getimagesize($absolute);
        self::assertIsArray($size);
        self::assertSame(IMAGETYPE_WEBP, $size[2]);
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

    public function testFoldersCanBeCreatedListedAndDeleted(): void
    {
        $folder = $this->service->createFolder('editor', '', 'Projects');

        self::assertSame('Projects', $folder['name']);
        self::assertSame('Projects', $folder['path']);
        self::assertTrue($folder['empty']);
        self::assertDirectoryExists($this->projectDir . '/public/uploads/editor/Projects');

        $folders = $this->service->folders('editor');

        self::assertCount(1, $folders);
        self::assertSame('Projects', $folders[0]['path']);
        self::assertTrue($folders[0]['empty']);

        $this->service->deleteFolder('editor', 'Projects');

        self::assertDirectoryDoesNotExist($this->projectDir . '/public/uploads/editor/Projects');
        self::assertSame([], $this->service->folders('editor'));
    }

    public function testNestedFoldersAndTree(): void
    {
        $this->service->createFolder('editor', '', 'a');
        $this->service->createFolder('editor', 'a', 'b');
        $this->service->createFolder('editor', 'a/b', 'c');

        $tree = $this->service->folderTree('editor');

        self::assertSame(['a', 'a/b', 'a/b/c'], array_column($tree, 'path'));
        self::assertSame([1, 2, 3], array_column($tree, 'depth'));
        self::assertSame(['a/b'], array_column($this->service->folders('editor', 'a'), 'path'));
        self::assertSame(['a/b/c'], array_column($this->service->folders('editor', 'a/b'), 'path'));
    }

    public function testFolderNamesAndPathsAreValidated(): void
    {
        $this->assertDomainError(fn() => $this->service->createFolder('editor', '', '../escape'));
        $this->assertDomainError(fn() => $this->service->createFolder('editor', '', 'a/b'));
        $this->assertDomainError(fn() => $this->service->createFolder('editor', '', 'a\\b'));
        $this->assertDomainError(fn() => $this->service->createFolder('editor', '', '.hidden'));
        $this->assertDomainError(fn() => $this->service->createFolder('editor', '', 'a.b'));
        $this->assertDomainError(fn() => $this->service->createFolder('editor', '', 'a b'));
        $this->assertDomainError(fn() => $this->service->createFolder('editor', '', ''));
        $this->assertDomainError(fn() => $this->service->list('editor', '../escape'));
    }

    public function testFolderNamesAreUniqueIgnoringCase(): void
    {
        $this->service->createFolder('editor', '', 'Photos');

        $this->assertDomainError(fn() => $this->service->createFolder('editor', '', 'photos'));
    }

    public function testFolderDepthIsLimited(): void
    {
        $this->service->createFolder('editor', '', 'a');
        $this->service->createFolder('editor', 'a', 'b');
        $this->service->createFolder('editor', 'a/b', 'c');
        $this->service->createFolder('editor', 'a/b/c', 'd');
        $this->service->createFolder('editor', 'a/b/c/d', 'e');

        $this->assertDomainError(fn() => $this->service->createFolder('editor', 'a/b/c/d/e', 'f'));
    }

    public function testNonEmptyFolderCannotBeDeleted(): void
    {
        $this->service->createFolder('editor', '', 'Projects');
        $source = $this->image('source.png', 40, 30, 'png');
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'source.png', 'image/png');
        $this->service->upload('editor', $file, 'Projects');

        $this->assertDomainError(fn() => $this->service->deleteFolder('editor', 'Projects'));

        self::assertDirectoryExists($this->projectDir . '/public/uploads/editor/Projects');
    }

    public function testEditorImageCanBeUploadedIntoFolder(): void
    {
        $this->service->createFolder('editor', '', 'Projects');
        $source = $this->image('source.png', 800, 400, 'png');
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'source.png', 'image/png');

        $item = $this->service->upload('editor', $file, 'Projects');

        self::assertStringStartsWith('uploads/editor/Projects/', $item['path']);
        self::assertSame([], $this->service->list('editor'));
        self::assertCount(1, $this->service->list('editor', 'Projects'));
        self::assertFileExists($this->projectDir . '/public/' . $item['path']);
    }

    public function testCoverCanBeUploadedIntoFolder(): void
    {
        $this->service->createFolder('covers', '', 'heroes');
        $source = $this->image('cover.png', 800, 600, 'png');
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'cover.png', 'image/png');

        $item = $this->service->upload('covers', $file, 'heroes');

        self::assertStringStartsWith('images/posts/heroes/', $item['path']);
        self::assertSame(1360, $item['width']);
        self::assertSame(480, $item['height']);
        self::assertSame($item['path'], $this->service->normalizeCoverPath($item['path']));
        self::assertFileExists($this->projectDir . '/public/' . $item['path']);
    }

    public function testFileCanBeDeleted(): void
    {
        $source = $this->image('source.png', 40, 30, 'png');
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'source.png', 'image/png');
        $item = $this->service->upload('editor', $file);

        $this->service->deleteFile('editor', $item['path']);

        self::assertFileDoesNotExist($this->projectDir . '/public/' . $item['path']);
        $this->assertDomainError(fn() => $this->service->deleteFile('editor', $item['path']));
        $this->assertDomainError(fn() => $this->service->deleteFile('editor', 'uploads/editor/../source.png'));
    }

    public function testFoldersCanBeRenamedAndMoved(): void
    {
        $this->service->createFolder('editor', '', 'a');
        $this->service->createFolder('editor', 'a', 'child');
        $this->service->createFolder('editor', '', 'b');

        $renamed = $this->service->renameFolder('editor', 'a/child', 'renamed');

        self::assertSame('a/renamed', $renamed['new_folder_path']);
        self::assertSame('uploads/editor/a/renamed/', $renamed['new_prefix']);
        self::assertDirectoryDoesNotExist($this->projectDir . '/public/uploads/editor/a/child');

        $moved = $this->service->moveFolder('editor', 'b', 'a');

        self::assertSame('a/b', $moved['new_folder_path']);
        self::assertSame('uploads/editor/a/b/', $moved['new_prefix']);
        self::assertDirectoryExists($this->projectDir . '/public/uploads/editor/a/b');

        $this->assertDomainError(fn() => $this->service->moveFolder('editor', 'a', 'a/renamed'));
        $this->assertDomainError(fn() => $this->service->renameFolder('editor', '', 'root'));
    }

    public function testFolderCannotBeMovedDeeperThanLimit(): void
    {
        $this->service->createFolder('editor', '', 'a');
        $this->service->createFolder('editor', 'a', 'b');
        $this->service->createFolder('editor', 'a/b', 'c');
        $this->service->createFolder('editor', 'a/b/c', 'd');
        $this->service->createFolder('editor', 'a/b/c/d', 'e');

        $this->service->createFolder('editor', '', 'target');

        $this->assertDomainError(fn() => $this->service->moveFolder('editor', 'a', 'target'));
    }

    public function testCoverPathTraversalIsRejected(): void
    {
        self::assertNull($this->service->normalizeCoverPath('../cover.jpg'));
        self::assertNull($this->service->normalizeCoverPath('images/posts/../cover.jpg'));
        self::assertNull($this->service->normalizeCoverPath('/images/posts/cover.jpg'));
        self::assertNull($this->service->normalizeCoverPath('images/posts/cover.php'));
        self::assertNull($this->service->normalizeCoverPath('images/posts/heroes/../cover.jpg'));
        self::assertNull($this->service->normalizeCoverPath('images/posts/heroes/unknown.jpg'));
    }

    public function testFileListSupportsSearchAndNameSorting(): void
    {
        $this->placeFile('uploads/editor', 'b-photo.png');
        $this->placeFile('uploads/editor', 'a-photo.png');
        $this->placeFile('uploads/editor', 'note.png');

        $found = $this->service->list('editor', '', 'photo');
        self::assertSame(['a-photo.png', 'b-photo.png'], array_column($found, 'name'));

        $sorted = $this->service->list('editor', '', '', 'name', 'asc');
        self::assertSame(['a-photo.png', 'b-photo.png', 'note.png'], array_column($sorted, 'name'));

        $reversed = $this->service->list('editor', '', '', 'name', 'desc');
        self::assertSame(['note.png', 'b-photo.png', 'a-photo.png'], array_column($reversed, 'name'));
    }

    public function testThumbnailIsGeneratedAndRemovedWithFile(): void
    {
        $source = $this->image('source.png', 1600, 800, 'png');
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'source.png', 'image/png');

        $item = $this->service->upload('editor', $file);
        $thumbs = $this->service->thumbnails('editor', $item['path']);

        self::assertNotNull($thumbs['base']);
        self::assertNotNull($thumbs['retina']);
        self::assertStringStartsWith('uploads/thumbs/editor/', $thumbs['base']);
        self::assertStringEndsWith('.webp', $thumbs['base']);
        self::assertStringEndsWith('@2x.webp', $thumbs['retina']);
        self::assertFileExists($this->projectDir . '/public/' . $thumbs['base']);
        self::assertFileExists($this->projectDir . '/public/' . $thumbs['retina']);
        self::assertSame([480, 240], array_slice(getimagesize($this->projectDir . '/public/' . $thumbs['base']) ?: [], 0, 2));
        self::assertSame([960, 480], array_slice(getimagesize($this->projectDir . '/public/' . $thumbs['retina']) ?: [], 0, 2));

        $this->service->deleteFile('editor', $item['path']);

        self::assertFileDoesNotExist($this->projectDir . '/public/' . $thumbs['base']);
        self::assertFileDoesNotExist($this->projectDir . '/public/' . $thumbs['retina']);
    }

    public function testFileCanBeRenamed(): void
    {
        $path = $this->placeFile('uploads/editor', 'old-name.png');

        $result = $this->service->renameFile('editor', $path, 'new-name');

        self::assertSame('uploads/editor/new-name.png', $result['new_path']);
        self::assertFileExists($this->projectDir . '/public/uploads/editor/new-name.png');
        self::assertFileDoesNotExist($this->projectDir . '/public/uploads/editor/old-name.png');

        $this->placeFile('uploads/editor', 'taken.png');
        $this->assertDomainError(fn() => $this->service->renameFile('editor', $result['new_path'], 'taken'));
        $this->assertDomainError(fn() => $this->service->renameFile('editor', $result['new_path'], 'a b'));
        $this->assertDomainError(fn() => $this->service->renameFile('editor', $result['new_path'], 'photo.jpg'));
        $this->assertDomainError(fn() => $this->service->renameFile('editor', $result['new_path'], '../escape'));
    }

    public function testFileCanBeMovedBetweenFolders(): void
    {
        $this->service->createFolder('editor', '', 'source');
        $this->service->createFolder('editor', '', 'target');
        $path = $this->placeFile('uploads/editor/source', 'photo.png');

        $result = $this->service->moveFile('editor', $path, 'target');

        self::assertSame('uploads/editor/target/photo.png', $result['new_path']);
        self::assertFileExists($this->projectDir . '/public/uploads/editor/target/photo.png');
        self::assertFileDoesNotExist($this->projectDir . '/public/uploads/editor/source/photo.png');

        $this->placeFile('uploads/editor/target', 'second.png');
        $this->assertDomainError(fn() => $this->service->moveFile('editor', $result['new_path'], 'missing'));
        $this->placeFile('uploads/editor/source', 'photo.png');
        $this->assertDomainError(fn() => $this->service->moveFile('editor', 'uploads/editor/source/photo.png', 'target'));
    }

    public function testFolderRenameDropsStaleThumbnails(): void
    {
        $this->service->createFolder('editor', '', 'old');
        $source = $this->image('thumb-source.png', 1600, 800, 'png');
        $file = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'thumb-source.png', 'image/png');
        $item = $this->service->upload('editor', $file, 'old');
        $thumbs = $this->service->thumbnails('editor', $item['path']);

        self::assertNotNull($thumbs['base']);
        self::assertNotNull($thumbs['retina']);
        self::assertFileExists($this->projectDir . '/public/' . $thumbs['base']);
        self::assertFileExists($this->projectDir . '/public/' . $thumbs['retina']);

        $this->service->renameFolder('editor', 'old', 'new');

        self::assertFileDoesNotExist($this->projectDir . '/public/' . $thumbs['base']);
        self::assertFileDoesNotExist($this->projectDir . '/public/' . $thumbs['retina']);
        $moved = $this->service->list('editor', 'new');
        self::assertCount(1, $moved);
        $regenerated = $this->service->thumbnails('editor', $moved[0]['path']);
        self::assertNotNull($regenerated['base']);
        self::assertNotNull($regenerated['retina']);
    }

    public function testMetadataFollowsRenameMoveFolderAndTrashLifecycle(): void
    {
        $path = $this->placeFile('uploads/editor', 'photo.png');
        $item = $this->service->updateMetadata('editor', $path, 'Alt текст', 'Подпись');

        self::assertSame('photo.png', $item['name']);
        self::assertSame(['alt' => 'Alt текст', 'caption' => 'Подпись'], $this->service->metadata('editor', $path));

        $renamed = $this->service->renameFile('editor', $path, 'renamed');
        $renamedPath = $renamed['new_path'];

        self::assertSame('uploads/editor/renamed.png', $renamedPath);
        self::assertSame(['alt' => 'Alt текст', 'caption' => 'Подпись'], $this->service->metadata('editor', $renamedPath));

        $this->service->createFolder('editor', '', 'target');
        $moved = $this->service->moveFile('editor', $renamedPath, 'target');
        $movedPath = $moved['new_path'];

        self::assertSame('uploads/editor/target/renamed.png', $movedPath);
        self::assertSame(['alt' => 'Alt текст', 'caption' => 'Подпись'], $this->service->metadata('editor', $movedPath));

        $folder = $this->service->renameFolder('editor', 'target', 'archive');

        self::assertSame('uploads/editor/archive/renamed.png', str_replace('target', 'archive', $movedPath));
        self::assertSame('archive', $folder['new_folder_path']);
        $folderPath = 'uploads/editor/archive/renamed.png';
        self::assertSame(['alt' => 'Alt текст', 'caption' => 'Подпись'], $this->service->metadata('editor', $folderPath));

        $this->service->deleteFile('editor', $folderPath);
        $entry = $this->service->trashItems()[0];

        self::assertSame('Alt текст', $entry['alt']);
        self::assertSame('Подпись', $entry['caption']);
        self::assertFileDoesNotExist($this->projectDir . '/storage/media-meta/editor/archive/renamed.png.json');

        $restored = $this->service->restoreFromTrash($entry['id']);

        self::assertSame($folderPath, $restored['new_path']);
        self::assertSame(['alt' => 'Alt текст', 'caption' => 'Подпись'], $this->service->metadata('editor', $folderPath));

        $this->service->updateMetadata('editor', $folderPath, '', '');
        self::assertSame(['alt' => '', 'caption' => ''], $this->service->metadata('editor', $folderPath));
    }

    public function testMetadataValidationRunsOnUpdate(): void
    {
        $path = $this->placeFile('uploads/editor', 'photo.png');

        $this->assertDomainError(fn() => $this->service->updateMetadata('editor', 'uploads/editor/missing.png', 'a', ''));
        $this->assertDomainError(fn() => $this->service->updateMetadata('other', $path, 'a', ''));
        $this->assertDomainError(fn() => $this->service->updateMetadata(
            'editor',
            $path,
            str_repeat('a', \App\Services\MediaMetadataService::MAX_ALT_LENGTH + 1),
            ''
        ));
        $this->assertDomainError(fn() => $this->service->updateMetadata(
            'editor',
            $path,
            '',
            str_repeat('a', \App\Services\MediaMetadataService::MAX_CAPTION_LENGTH + 1)
        ));
    }

    private function placeFile(string $directory, string $name, int $width = 40, int $height = 30): string
    {
        $source = $this->image('src-' . bin2hex(random_bytes(4)) . '.png', $width, $height, 'png');
        $absolute = $this->projectDir . '/public/' . $directory;
        @mkdir($absolute, 0o775, true);
        copy($source, $absolute . '/' . $name);

        return $directory . '/' . $name;
    }

    private function noisyImageFile(string $name, int $width, int $height): string
    {
        @mkdir($this->projectDir, 0o775, true);
        $path = $this->projectDir . '/' . $name;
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

        imagepng($image, $path);
        imagedestroy($image);

        return $path;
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
