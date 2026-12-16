<?php

declare(strict_types=1);

namespace Tests;

use App\Services\MediaMetadataService;
use DomainException;
use PHPUnit\Framework\TestCase;

final class MediaMetadataServiceTest extends TestCase
{
    private string $projectDir;
    private MediaMetadataService $service;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-meta-' . bin2hex(random_bytes(6));
        $this->service = new MediaMetadataService($this->projectDir);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
    }

    public function testSaveReadOverwriteAndClearMetadata(): void
    {
        $path = 'uploads/editor/photo.png';

        self::assertSame(['alt' => '', 'caption' => ''], $this->service->get('editor', $path));

        $saved = $this->service->save('editor', $path, '  Кот на окне  ', ' Подпись к фото ');

        self::assertSame(['alt' => 'Кот на окне', 'caption' => 'Подпись к фото'], $saved);
        self::assertSame($saved, $this->service->get('editor', $path));
        self::assertFileExists($this->projectDir . '/storage/media-meta/editor/photo.png.json');

        $meta = json_decode(
            (string) file_get_contents($this->projectDir . '/storage/media-meta/editor/photo.png.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertSame('Кот на окне', $meta['alt']);
        self::assertSame('Подпись к фото', $meta['caption']);

        $this->service->save('editor', $path, 'Новый alt', '');
        self::assertSame(['alt' => 'Новый alt', 'caption' => ''], $this->service->get('editor', $path));

        $this->service->save('editor', $path, '', '');
        self::assertSame(['alt' => '', 'caption' => ''], $this->service->get('editor', $path));
        self::assertFileDoesNotExist($this->projectDir . '/storage/media-meta/editor/photo.png.json');
        self::assertDirectoryDoesNotExist($this->projectDir . '/storage/media-meta/editor');
    }

    public function testUnicodeLengthsAreValidated(): void
    {
        $path = 'uploads/editor/photo.png';

        $this->service->save('editor', $path, str_repeat('я', MediaMetadataService::MAX_ALT_LENGTH), '');
        $this->service->save(
            'editor',
            $path,
            '',
            str_repeat('ж', MediaMetadataService::MAX_CAPTION_LENGTH)
        );

        $this->assertDomainError(fn() => $this->service->save(
            'editor',
            $path,
            str_repeat('я', MediaMetadataService::MAX_ALT_LENGTH + 1),
            ''
        ));
        $this->assertDomainError(fn() => $this->service->save(
            'editor',
            $path,
            '',
            str_repeat('ж', MediaMetadataService::MAX_CAPTION_LENGTH + 1)
        ));
    }

    public function testInvalidScopesAndPathsAreRejected(): void
    {
        $this->assertDomainError(fn() => $this->service->get('other', 'uploads/editor/photo.png'));
        $this->assertDomainError(fn() => $this->service->get('editor', 'images/posts/photo.png'));
        $this->assertDomainError(fn() => $this->service->save('editor', 'uploads/editor/../escape.png', 'a', ''));
        $this->assertDomainError(fn() => $this->service->save('editor', 'uploads/editor//photo.png', 'a', ''));
        $this->assertDomainError(fn() => $this->service->save('editor', '/uploads/editor/photo.png', 'a', ''));
        $this->assertDomainError(fn() => $this->service->moveFile('editor', 'uploads/editor/a.png', 'uploads/editor/../b.png'));
    }

    public function testFileMetadataMovesBetweenFolders(): void
    {
        $this->service->save('editor', 'uploads/editor/old/photo.png', 'Alt', 'Caption');

        $this->service->moveFile('editor', 'uploads/editor/old/photo.png', 'uploads/editor/new/photo.png');

        self::assertSame(['alt' => '', 'caption' => ''], $this->service->get('editor', 'uploads/editor/old/photo.png'));
        self::assertSame(
            ['alt' => 'Alt', 'caption' => 'Caption'],
            $this->service->get('editor', 'uploads/editor/new/photo.png')
        );
        self::assertDirectoryDoesNotExist($this->projectDir . '/storage/media-meta/editor/old');

        // Перенос файла без метаданных не создаёт лишних файлов.
        $this->service->moveFile('editor', 'uploads/editor/new/empty.png', 'uploads/editor/new/renamed.png');
        self::assertFileDoesNotExist($this->projectDir . '/storage/media-meta/editor/new/empty.png.json');
    }

    public function testFolderMetadataMovesAndDeletes(): void
    {
        $this->service->save('editor', 'uploads/editor/a/b/one.png', 'Первый', '');
        $this->service->save('covers', 'images/posts/a/b/two.jpg', 'Второй', '');

        $this->service->moveFolder('editor', 'a', 'c');

        self::assertSame(['alt' => 'Первый', 'caption' => ''], $this->service->get('editor', 'uploads/editor/c/b/one.png'));
        self::assertSame(['alt' => '', 'caption' => ''], $this->service->get('editor', 'uploads/editor/a/b/one.png'));
        self::assertSame(['alt' => 'Второй', 'caption' => ''], $this->service->get('covers', 'images/posts/a/b/two.jpg'));

        $this->service->moveFolder('editor', 'c/b', 'a/b');

        self::assertSame(['alt' => 'Первый', 'caption' => ''], $this->service->get('editor', 'uploads/editor/a/b/one.png'));

        $this->service->deleteFolder('editor', 'a');

        self::assertSame(['alt' => '', 'caption' => ''], $this->service->get('editor', 'uploads/editor/a/b/one.png'));
        self::assertDirectoryDoesNotExist($this->projectDir . '/storage/media-meta/editor/a');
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
