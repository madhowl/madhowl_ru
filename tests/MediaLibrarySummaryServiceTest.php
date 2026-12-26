<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\User;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Services\CoverImageService;
use App\Services\ImageOptimizationService;
use App\Services\MediaLibrarySummaryService;
use App\Services\MediaManagerService;
use App\Services\MediaMetadataService;
use App\Services\MediaReferenceService;
use App\Services\MediaThumbnailService;
use App\Services\MediaTrashService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

final class MediaLibrarySummaryServiceTest extends TestCase
{
    private string $projectDir;
    private MediaManagerService $manager;
    private MediaTrashService $trash;
    private MediaLibrarySummaryService $summary;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-media-summary-' . bin2hex(random_bytes(6));

        foreach ([
            'public/images/posts/sub',
            'public/uploads/editor',
            'storage/trash/media',
            'storage/media-meta',
        ] as $directory) {
            mkdir($this->projectDir . '/' . $directory, 0o775, true);
        }

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Schema::create($capsule, true);

        $thumbnails = new MediaThumbnailService($this->projectDir);
        $this->trash = new MediaTrashService($this->projectDir, $thumbnails);
        $this->manager = new MediaManagerService(
            $this->projectDir,
            new CoverImageService($this->projectDir, $thumbnails),
            $thumbnails,
            $this->trash,
            new MediaMetadataService($this->projectDir),
            new ImageOptimizationService(),
        );
        $this->summary = new MediaLibrarySummaryService(
            $this->manager,
            new MediaReferenceService(new ArticleRepository(), new BookRepository()),
            $this->trash,
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
    }

    public function testSummaryCountsFilesBytesUnusedFilesAndTrash(): void
    {
        $usedCover = $this->placeImage('public/images/posts/used.png', 20, 10);
        $unusedCover = $this->placeImage('public/images/posts/unused.png', 30, 10);
        $nestedCover = $this->placeImage('public/images/posts/sub/nested.png', 40, 10);
        $usedInline = $this->placeImage('public/uploads/editor/inline.png', 50, 10);
        $unusedInline = $this->placeImage('public/uploads/editor/orphan.png', 60, 10);
        $trashedInline = $this->placeImage('public/uploads/editor/old.png', 70, 10);

        $user = User::query()->create([
            'name' => 'Автор',
            'email' => 'author@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        Article::query()->create([
            'author_id' => (int) $user->id,
            'title' => 'Статья',
            'slug' => 'article',
            'content' => '<p><img src="/uploads/editor/inline.png"></p>',
            'cover_path' => 'images/posts/used.png',
            'status' => ArticleStatus::Published,
        ]);

        $expectedTrashBytes = (int) filesize($trashedInline);
        $this->manager->deleteFile('editor', 'uploads/editor/old.png');

        $summary = $this->summary->summary();
        $expectedBytes = (int) filesize($usedCover)
            + (int) filesize($unusedCover)
            + (int) filesize($nestedCover)
            + (int) filesize($usedInline)
            + (int) filesize($unusedInline);

        self::assertSame(5, $summary['files']);
        self::assertSame($expectedBytes, $summary['bytes']);
        self::assertNotSame('0 Б', $summary['size']);
        self::assertSame(3, $summary['unused']);
        self::assertSame(
            (int) filesize($unusedCover) + (int) filesize($nestedCover) + (int) filesize($unusedInline),
            $summary['unused_bytes'],
        );
        self::assertSame('/admin/media', $summary['url']);
        self::assertSame('/admin/media#upload', $summary['upload_url']);
        self::assertSame('/admin/media/summary/refresh', $summary['refresh_url']);

        $covers = $summary['scopes']['covers'];
        self::assertSame('Обложки', $covers['label']);
        self::assertSame(3, $covers['files']);
        self::assertSame(
            (int) filesize($usedCover) + (int) filesize($unusedCover) + (int) filesize($nestedCover),
            $covers['bytes'],
        );
        self::assertSame(2, $covers['unused']);
        self::assertSame((int) filesize($unusedCover) + (int) filesize($nestedCover), $covers['unused_bytes']);
        self::assertSame('/admin/media?scope=covers', $covers['url']);
        self::assertSame('/admin/media?scope=covers&unused=1', $covers['unused_url']);
        self::assertSame('/admin/media?scope=covers#upload', $covers['upload_url']);

        $editor = $summary['scopes']['editor'];
        self::assertSame('Изображения статей', $editor['label']);
        self::assertSame(2, $editor['files']);
        self::assertSame((int) filesize($usedInline) + (int) filesize($unusedInline), $editor['bytes']);
        self::assertSame(1, $editor['unused']);
        self::assertSame((int) filesize($unusedInline), $editor['unused_bytes']);
        self::assertSame('/admin/media?scope=editor', $editor['url']);
        self::assertSame('/admin/media?scope=editor&unused=1', $editor['unused_url']);
        self::assertSame('/admin/media?scope=editor#upload', $editor['upload_url']);

        self::assertSame(1, $summary['trash']['files']);
        self::assertSame($expectedTrashBytes, $summary['trash']['bytes']);
        self::assertSame(MediaTrashService::TTL_DAYS, $summary['trash']['ttl_days']);
        self::assertSame('/admin/media?tab=trash', $summary['trash']['url']);
    }

    public function testSummaryHandlesEmptyScopes(): void
    {
        $summary = $this->summary->summary();

        self::assertSame(0, $summary['files']);
        self::assertSame(0, $summary['bytes']);
        self::assertSame('0 Б', $summary['size']);
        self::assertSame(0, $summary['unused']);
        self::assertSame(0, $summary['unused_bytes']);
        self::assertSame('0 Б', $summary['unused_size']);
        self::assertSame(0, $summary['scopes']['covers']['files']);
        self::assertSame(0, $summary['scopes']['editor']['files']);
        self::assertSame(0, $summary['trash']['files']);
        self::assertSame(0, $summary['trash']['bytes']);
        self::assertSame('0 Б', $summary['trash']['size']);
    }

    public function testSummaryIsCachedUntilTtlExpires(): void
    {
        $now = 1_700_000_000;
        $cacheDirectory = $this->projectDir . '/storage/cache';
        $clock = static function () use (&$now): int {
            return $now;
        };
        $summary = $this->cachedSummary($cacheDirectory, 300, $clock);

        $this->placeImage('public/images/posts/first.png', 20, 10);
        self::assertSame(1, $summary->summary()['files']);

        $cachePath = $cacheDirectory . '/media-library-summary.json';
        self::assertFileExists($cachePath);

        $this->placeImage('public/images/posts/second.png', 30, 10);
        self::assertSame(1, $summary->summary()['files']);

        $now += 299;
        self::assertSame(1, $summary->summary()['files']);

        $now += 1;
        self::assertSame(2, $summary->summary()['files']);
    }

    public function testSummaryRebuildsCorruptedCacheAndCanBeCleared(): void
    {
        $cacheDirectory = $this->projectDir . '/storage/cache';
        mkdir($cacheDirectory, 0o775, true);
        $cachePath = $cacheDirectory . '/media-library-summary.json';
        file_put_contents($cachePath, '{broken');

        $clock = static fn(): int => 1_700_000_000;
        $summary = $this->cachedSummary($cacheDirectory, 300, $clock);
        $this->placeImage('public/uploads/editor/one.png', 20, 10);

        self::assertSame(1, $summary->summary()['files']);

        $decoded = json_decode((string) file_get_contents($cachePath), true);
        self::assertIsArray($decoded);
        self::assertSame(1, $decoded['version'] ?? null);
        self::assertSame(1, $decoded['summary']['files'] ?? null);

        $summary->clearCache();
        self::assertFileDoesNotExist($cachePath);

        self::assertSame(1, $summary->summary()['files']);
        self::assertFileExists($cachePath);
    }

    /**
     * @param callable(): int $clock
     */
    private function cachedSummary(string $cacheDirectory, int $ttlSeconds, callable $clock): MediaLibrarySummaryService
    {
        return new MediaLibrarySummaryService(
            $this->manager,
            new MediaReferenceService(new ArticleRepository(), new BookRepository()),
            $this->trash,
            $cacheDirectory,
            $ttlSeconds,
            $clock,
        );
    }

    private function placeImage(string $relativePath, int $width, int $height): string
    {
        $absolute = $this->projectDir . '/' . $relativePath;
        @mkdir(dirname($absolute), 0o775, true);
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 200));
        imagepng($image, $absolute);
        imagedestroy($image);

        return $absolute;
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
