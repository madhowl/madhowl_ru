<?php

declare(strict_types=1);

namespace Tests;

use App\Core\PathNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PathNormalizerTest extends TestCase
{
    public function testNormalizesPaths(): void
    {
        self::assertSame('/', PathNormalizer::normalize(''));
        self::assertSame('/', PathNormalizer::normalize('///'));
        self::assertSame('/blog/post', PathNormalizer::normalize('/blog/post/'));
        self::assertSame('/blog/post', PathNormalizer::normalize('blog//post'));
        self::assertSame('/blog/post', PathNormalizer::normalize("/blog\\post\x00/"));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function staticPaths(): array
    {
        return [
            'assets' => ['/assets/app.css'],
            'images' => ['/images/posts/cover.jpg'],
            'uploads' => ['/uploads/editor/file.png'],
            'static' => ['/static/data.json'],
            'favicon' => ['/favicon.ico'],
            'favicon-png' => ['/favicon-32.png'],
            'css' => ['/theme/site.css'],
            'image' => ['/preview/photo.webp'],
            'font' => ['/fonts/font.woff2'],
            'media' => ['/video/demo.mp4'],
            'archive' => ['/files/backup.zip'],
        ];
    }

    #[DataProvider('staticPaths')]
    public function testDetectsStaticAssets(string $path): void
    {
        self::assertTrue(PathNormalizer::isStaticAsset($path));
    }

    public function testPagePathsAreNotStaticAssets(): void
    {
        self::assertFalse(PathNormalizer::isStaticAsset('/'));
        self::assertFalse(PathNormalizer::isStaticAsset('/blog/old-page'));
        self::assertFalse(PathNormalizer::isStaticAsset('/admin/redirects'));
        self::assertFalse(PathNormalizer::isStaticAsset('/assets-info'));
    }
}
