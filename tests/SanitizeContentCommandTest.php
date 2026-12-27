<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\Page;
use App\Models\User;
use App\Services\ContentSanitizer;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

final class SanitizeContentCommandTest extends TestCase
{
    private string $tempDir;
    private string $databasePath;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/mvc-sanitize-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0o775, true);
        $this->databasePath = $this->tempDir . '/blog.sqlite';
        touch($this->databasePath);

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Schema::create($capsule, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($this->tempDir);
    }

    public function testDryRunReportsUnsafeContentInArticlesAndPages(): void
    {
        $article = $this->article('dirty', '<p>Статья</p><script>alert(1)</script>');
        $page = $this->page('dirty', '<p>Страница</p><a href="javascript:alert(1)">ссылка</a>');

        $result = $this->runCommand(['--dry-run']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString(
            'Проверено записей: 2 (статьи: 1, страницы: 1, главы: 0). Требуют очистки: 2',
            $result['output'],
        );
        self::assertStringContainsString('статьи: 1 (ID: ' . $article->id . ')', $result['output']);
        self::assertStringContainsString('страницы: 1 (ID: ' . $page->id . ')', $result['output']);
        self::assertStringContainsString('Запустите с --apply', $result['output']);
        self::assertStringContainsString(
            '<script>alert(1)</script>',
            (string) Article::query()->find($article->id)?->content,
        );
        self::assertStringContainsString(
            'javascript:alert(1)',
            (string) Page::query()->find($page->id)?->content,
        );
    }

    public function testApplySanitizesArticlesAndPages(): void
    {
        $dirtyArticle = $this->article('dirty', '<p>Статья</p><script>alert(1)</script>');
        $cleanArticle = $this->article('clean', '<p>Безопасная статья</p>');
        $dirtyPage = $this->page('dirty', '<p>Страница</p><script>alert(2)</script>');
        $cleanPage = $this->page('clean', '<p>Безопасная страница</p>');

        $result = $this->runCommand(['--apply']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString(
            'Проверено записей: 4 (статьи: 2, страницы: 2, главы: 0). Очищено: 2',
            $result['output'],
        );
        self::assertStringContainsString('статьи: 1 (ID: ' . $dirtyArticle->id . ')', $result['output']);
        self::assertStringContainsString('страницы: 1 (ID: ' . $dirtyPage->id . ')', $result['output']);

        $sanitizer = new ContentSanitizer();
        $savedArticle = Article::query()->find($dirtyArticle->id);
        $savedPage = Page::query()->find($dirtyPage->id);

        self::assertSame(
            $sanitizer->sanitize('<p>Статья</p><script>alert(1)</script>'),
            (string) $savedArticle?->content,
        );
        self::assertSame(
            $sanitizer->sanitize('<p>Страница</p><script>alert(2)</script>'),
            (string) $savedPage?->content,
        );
        self::assertStringNotContainsString('<script', (string) $savedArticle?->content);
        self::assertStringNotContainsString('<script', (string) $savedPage?->content);
        self::assertSame(
            '<p>Безопасная статья</p>',
            (string) Article::query()->find($cleanArticle->id)?->content,
        );
        self::assertSame(
            '<p>Безопасная страница</p>',
            (string) Page::query()->find($cleanPage->id)?->content,
        );

        $clean = $this->runCommand(['--dry-run']);

        self::assertSame(0, $clean['exit']);
        self::assertStringContainsString(
            'Проверено записей: 4 (статьи: 2, страницы: 2, главы: 0). Опасной разметки не найдено.',
            $clean['output'],
        );
    }

    public function testApplySanitizesChaptersIncludingTrashed(): void
    {
        $author = User::query()->firstOrCreate(
            ['email' => 'author@example.com'],
            [
                'name' => 'Автор',
                'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            ],
        );

        $book = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $author->id,
            'title' => 'Книга',
            'slug' => 'book',
            'status' => BookStatus::Draft,
        ]);

        $active = BookChapter::query()->create([
            'book_id' => $book->id,
            'title' => 'Активная глава',
            'slug' => 'active',
            'content' => '<p>Текст</p><script>alert(1)</script>',
            'sort_order' => 1,
        ]);

        $trashed = BookChapter::query()->create([
            'book_id' => $book->id,
            'title' => 'Удалённая глава',
            'slug' => 'trashed',
            'content' => '<p>Текст</p><a href="javascript:alert(2)">ссылка</a>',
            'sort_order' => 2,
        ]);
        $trashed->delete();

        BookChapter::withTrashed()->whereKey($trashed->id)->update([
            'updated_at' => Carbon::parse('2025-01-01 00:00:00')->toDateTimeString(),
        ]);

        $dryRun = $this->runCommand(['--dry-run']);

        self::assertSame(0, $dryRun['exit']);
        self::assertStringContainsString(
            'Проверено записей: 2 (статьи: 0, страницы: 0, главы: 2). Требуют очистки: 2',
            $dryRun['output'],
        );
        self::assertStringContainsString(
            'главы: 2 (ID: ' . $active->id . ', ' . $trashed->id . ' (в корзине))',
            $dryRun['output'],
        );

        $apply = $this->runCommand(['--apply']);

        self::assertSame(0, $apply['exit']);
        self::assertStringContainsString(
            'Проверено записей: 2 (статьи: 0, страницы: 0, главы: 2). Очищено: 2',
            $apply['output'],
        );

        $sanitizer = new ContentSanitizer();
        $savedActive = BookChapter::query()->find($active->id);
        $savedTrashed = BookChapter::withTrashed()->find($trashed->id);

        self::assertSame(
            $sanitizer->sanitize('<p>Текст</p><script>alert(1)</script>'),
            (string) $savedActive?->content,
        );
        self::assertSame(
            $sanitizer->sanitize('<p>Текст</p><a href="javascript:alert(2)">ссылка</a>'),
            (string) $savedTrashed?->content,
        );
        self::assertNotNull($savedTrashed?->deleted_at);
        self::assertSame('2025-01-01 00:00:00', $savedTrashed?->updated_at?->toDateTimeString());

        $clean = $this->runCommand(['--dry-run']);

        self::assertSame(0, $clean['exit']);
        self::assertStringContainsString(
            'Проверено записей: 2 (статьи: 0, страницы: 0, главы: 2). Опасной разметки не найдено.',
            $clean['output'],
        );
    }

    private function article(string $slug, string $content): Article
    {
        $user = User::query()->firstOrCreate(
            ['email' => 'author@example.com'],
            [
                'name' => 'Автор',
                'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            ],
        );

        return Article::query()->create([
            'author_id' => $user->id,
            'title' => 'Статья ' . $slug,
            'slug' => $slug,
            'content' => $content,
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
    }

    private function page(string $slug, string $content): Page
    {
        return Page::query()->create([
            'title' => 'Страница ' . $slug,
            'slug' => $slug,
            'content' => $content,
        ]);
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, output: string}
     */
    private function runCommand(array $args): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/sanitize-content.php'], $args);
        $process = proc_open(
            $command,
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            dirname(__DIR__),
            [
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $this->databasePath,
                'PATH' => (string) getenv('PATH'),
            ],
        );

        self::assertIsResource($process);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exit' => proc_close($process),
            'output' => trim((string) $stdout . "\n" . (string) $stderr),
        ];
    }
}
