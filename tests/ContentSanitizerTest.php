<?php

declare(strict_types=1);

namespace Tests;

use App\Services\ContentSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContentSanitizerTest extends TestCase
{
    private ContentSanitizer $sanitizer;

    protected function setUp(): void
    {
        $this->sanitizer = new ContentSanitizer();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function dangerousMarkup(): array
    {
        return [
            'script' => ['<p>До</p><script>alert(1)</script><p>После</p>', '<p>До</p><p>После</p>'],
            'event handler' => ['<img src="/images/posts/a.jpg" onerror="alert(1)">', '<img src="/images/posts/a.jpg" />'],
            'javascript link' => ['<a href="javascript:alert(1)">Клик</a>', '<a>Клик</a>'],
            'data image' => ['<img src="data:image/svg+xml;base64,PHN2Zz4=">', '<img />'],
            'iframe' => ['<iframe src="https://evil.example"></iframe>', ''],
            'style attribute' => ['<p style="position:fixed;inset:0">Текст</p>', '<p>Текст</p>'],
            'svg' => ['<svg onload="alert(1)"><circle /></svg>', ''],
        ];
    }

    #[DataProvider('dangerousMarkup')]
    public function testRemovesDangerousMarkup(string $html, string $expected): void
    {
        self::assertSame($expected, $this->sanitizer->sanitize($html));
    }

    public function testKeepsEditorMarkup(): void
    {
        $html = '<h2 id="section">Заголовок</h2>'
            . '<p>Текст <strong>жирный</strong> и <code class="language-php">echo</code>.</p>'
            . '<pre class="language-php"><code>echo "hi";</code></pre>'
            . '<figure class="image"><img src="/uploads/editor/photo.jpg" alt="Фото" width="800" height="600" loading="lazy">'
            . '<figcaption>Подпись</figcaption></figure>'
            . '<ul><li>Пункт</li></ul>'
            . '<table><thead><tr><th scope="col">A</th></tr></thead><tbody><tr><td colspan="1">B</td></tr></tbody></table>';

        $sanitized = $this->sanitizer->sanitize($html);

        foreach (['<h2 id="section">', '<strong>', '<code class="language-php">', '<pre class="language-php">', '<figure class="image">', 'alt="Фото"', 'width="800"', '<figcaption>', '<th scope="col">', '<td colspan="1">'] as $fragment) {
            self::assertStringContainsString($fragment, $sanitized);
        }
    }

    public function testKeepsRelativeLinksAndImages(): void
    {
        $html = '<a href="/post/next">Далее</a><img src="/images/posts/cover.jpg" alt="">';
        $sanitized = $this->sanitizer->sanitize($html);

        self::assertStringContainsString('href="/post/next"', $sanitized);
        self::assertStringContainsString('src="/images/posts/cover.jpg"', $sanitized);
    }

    public function testUnwrapsHtml5Wrappers(): void
    {
        $html = '<section><p>Текст</p></section>';

        self::assertSame('<p>Текст</p>', $this->sanitizer->sanitize($html));
    }
}
