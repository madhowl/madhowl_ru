<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Logger;
use App\Core\Schema;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\ContentView;
use App\Models\User;
use App\Models\ViewTarget;
use App\Repositories\ViewRepository;
use App\Services\ViewService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;

final class ViewServiceTest extends TestCase
{
    private ViewService $views;
    private ViewRepository $repository;
    private User $author;
    private Article $article;
    private Book $book;
    private BookChapter $chapter;

    protected function setUp(): void
    {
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
        $_SESSION = [];

        $this->repository = new ViewRepository();
        $this->views = new ViewService($this->repository);

        $this->author = User::query()->create([
            'name' => 'Автор',
            'email' => 'author@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        $this->article = Article::query()->create([
            'author_id' => $this->author->id,
            'title' => 'Статья',
            'slug' => 'article',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);

        $this->book = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $this->author->id,
            'title' => 'Книга',
            'slug' => 'book',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);

        $this->chapter = BookChapter::query()->create([
            'book_id' => $this->book->id,
            'title' => 'Глава',
            'slug' => 'chapter',
            'content' => '<p>Текст главы</p>',
            'sort_order' => 1,
        ]);
    }

    public function testTrackCountsOncePerSessionAndIgnoresBotsAndPrefetch(): void
    {
        $request = $this->request();

        $this->views->track($request, ViewTarget::Article, (int) $this->article->id);
        $this->views->track($request, ViewTarget::Article, (int) $this->article->id);

        self::assertSame(1, $this->repository->totalsFor(ViewTarget::Article, [(int) $this->article->id])[(int) $this->article->id] ?? 0);

        $this->views->track(
            $this->request('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'),
            ViewTarget::Article,
            (int) $this->article->id,
        );
        $this->views->track(
            $this->request(headers: ['Sec-Purpose' => 'prefetch']),
            ViewTarget::Article,
            (int) $this->article->id,
        );
        $this->views->track(
            $this->request(''),
            ViewTarget::Article,
            (int) $this->article->id,
        );
        $this->views->track(
            new ServerRequest(method: 'POST', uri: '/post/article', headers: ['User-Agent' => 'Mozilla/5.0']),
            ViewTarget::Article,
            (int) $this->article->id,
        );

        self::assertSame(1, $this->repository->totalsFor(ViewTarget::Article, [(int) $this->article->id])[(int) $this->article->id] ?? 0);

        $_SESSION = [];
        $this->views->track($request, ViewTarget::Article, (int) $this->article->id);

        self::assertSame(2, $this->repository->totalsFor(ViewTarget::Article, [(int) $this->article->id])[(int) $this->article->id] ?? 0);
    }

    public function testTrackCountsBooksAndChaptersSeparately(): void
    {
        $request = $this->request();

        $this->views->track($request, ViewTarget::Book, (int) $this->book->id);
        $this->views->track($request, ViewTarget::Chapter, (int) $this->chapter->id);

        self::assertSame([(int) $this->book->id => 1], $this->views->totalsFor(ViewTarget::Book, [(int) $this->book->id]));
        self::assertSame([(int) $this->chapter->id => 1], $this->views->totalsFor(ViewTarget::Chapter, [(int) $this->chapter->id]));
    }

    public function testDashboardAggregatesTotalsChartAndTopContent(): void
    {
        $this->views->track($this->request(), ViewTarget::Article, (int) $this->article->id);
        $this->views->track($this->request(), ViewTarget::Book, (int) $this->book->id);
        $this->views->track($this->request(), ViewTarget::Chapter, (int) $this->chapter->id);

        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $this->article->id,
            'viewed_on' => Carbon::now()->subDays(2)->toDateString(),
            'view_count' => 5,
        ]);

        $stats = $this->views->dashboardStats(30, 14, 10);

        self::assertSame(8, $stats['total']);
        self::assertSame(8, $stats['period']);
        self::assertSame(['article' => 6, 'book' => 1, 'chapter' => 1], $stats['by_target']);
        self::assertCount(14, $stats['daily']);
        self::assertSame(8, array_sum(array_column($stats['daily'], 'count')));
        self::assertSame(3, count($stats['top']));
        self::assertSame('Статья', $stats['top'][0]['title']);
        self::assertSame(6, $stats['top'][0]['views']);
        self::assertSame('/admin/articles/' . $this->article->id . '/edit', $stats['top'][0]['url']);
        self::assertSame('Глава', $stats['top'][2]['title']);
        self::assertSame('Книга', $stats['top'][2]['subtitle']);
    }

    public function testDashboardStatsFilterByAuthor(): void
    {
        $other = User::query()->create([
            'name' => 'Другой автор',
            'email' => 'other@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        $foreignArticle = Article::query()->create([
            'author_id' => $other->id,
            'title' => 'Чужая статья',
            'slug' => 'foreign-article',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        $foreignBook = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $other->id,
            'title' => 'Чужая книга',
            'slug' => 'foreign-book',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        $foreignChapter = BookChapter::query()->create([
            'book_id' => $foreignBook->id,
            'title' => 'Чужая глава',
            'slug' => 'foreign-chapter',
            'content' => '<p>Текст</p>',
            'sort_order' => 1,
        ]);

        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $this->article->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 3,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Book,
            'viewable_id' => (int) $this->book->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 2,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Chapter,
            'viewable_id' => (int) $this->chapter->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 1,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $foreignArticle->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 10,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Chapter,
            'viewable_id' => (int) $foreignChapter->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 7,
        ]);

        $stats = $this->views->dashboardStats(30, 14, 10, (int) $this->author->id);

        self::assertSame(6, $stats['total']);
        self::assertSame(6, $stats['period']);
        self::assertSame(6, $stats['today']);
        self::assertSame(['article' => 3, 'book' => 2, 'chapter' => 1], $stats['by_target']);
        self::assertSame(6, array_sum(array_column($stats['daily'], 'count')));
        self::assertCount(3, $stats['top']);
        self::assertSame('Статья', $stats['top'][0]['title']);
        self::assertSame(3, $stats['top'][0]['views']);

        $titles = array_column($stats['top'], 'title');
        self::assertNotContains('Чужая статья', $titles);
        self::assertNotContains('Чужая глава', $titles);
    }

    public function testDashboardStatsComputePeriodDeltaAndFilterTopType(): void
    {
        $rows = [
            [ViewTarget::Article, (int) $this->article->id, 0, 5],
            [ViewTarget::Article, (int) $this->article->id, 10, 4],
            [ViewTarget::Article, (int) $this->article->id, 40, 100],
            [ViewTarget::Book, (int) $this->book->id, 0, 3],
            [ViewTarget::Book, (int) $this->book->id, 10, 1],
            [ViewTarget::Chapter, (int) $this->chapter->id, 2, 2],
        ];

        foreach ($rows as [$target, $id, $daysAgo, $count]) {
            ContentView::query()->create([
                'viewable_type' => $target,
                'viewable_id' => $id,
                'viewed_on' => Carbon::now()->subDays($daysAgo)->toDateString(),
                'view_count' => $count,
            ]);
        }

        $stats = $this->views->dashboardStats(7, 7, 10);

        self::assertSame(115, $stats['total']);
        self::assertSame(10, $stats['period']);
        self::assertSame(5, $stats['previous_period']);
        self::assertSame(100, $stats['delta']);
        self::assertSame(7, $stats['period_days']);
        self::assertCount(7, $stats['daily']);
        self::assertSame('Статья', $stats['top'][0]['title']);
        self::assertSame(5, $stats['top'][0]['views']);

        $booksOnly = $this->views->dashboardStats(7, 7, 10, null, ViewTarget::Book);

        self::assertCount(1, $booksOnly['top']);
        self::assertSame('Книга', $booksOnly['top'][0]['title']);
        self::assertSame(3, $booksOnly['top'][0]['views']);

        $chaptersOnly = $this->views->dashboardStats(7, 7, 10, null, ViewTarget::Chapter);

        self::assertCount(1, $chaptersOnly['top']);
        self::assertSame('Глава', $chaptersOnly['top'][0]['title']);
        self::assertSame(2, $chaptersOnly['top'][0]['views']);
    }

    public function testDeltaPercentReturnsNullForZeroPrevious(): void
    {
        self::assertNull(ViewService::deltaPercent(10, 0));
        self::assertNull(ViewService::deltaPercent(0, 0));
        self::assertSame(0, ViewService::deltaPercent(5, 5));
        self::assertSame(100, ViewService::deltaPercent(10, 5));
        self::assertSame(-50, ViewService::deltaPercent(5, 10));
    }

    public function testForgetRemovesBookAndChapterCounters(): void
    {
        $this->views->track($this->request(), ViewTarget::Book, (int) $this->book->id);
        $this->views->track($this->request(), ViewTarget::Chapter, (int) $this->chapter->id);

        $this->views->forgetBook((int) $this->book->id);

        self::assertSame([], $this->views->totalsFor(ViewTarget::Book, [(int) $this->book->id]));
        self::assertSame([], $this->views->totalsFor(ViewTarget::Chapter, [(int) $this->chapter->id]));
    }

    public function testTrackLogsUnexpectedErrorsWithoutBreakingPage(): void
    {
        $basePath = sys_get_temp_dir() . '/mvc-view-log-' . bin2hex(random_bytes(6));
        mkdir($basePath, 0o775, true);
        Carbon::setTestNow(Carbon::parse('2026-12-21 10:15:00 UTC'));

        try {
            $views = new ViewService($this->repository, new Logger($basePath));
            Article::query()->getConnection()->getSchemaBuilder()->dropIfExists('content_views');

            $views->track($this->request(), ViewTarget::Article, (int) $this->article->id);

            $path = $basePath . '/storage/logs/app-2026-12-21.log';
            self::assertFileExists($path);
            $raw = (string) file_get_contents($path);
            $entry = json_decode(trim($raw), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame('error', $entry['level']);
            self::assertStringContainsString('Не удалось учесть просмотр:', $entry['message']);
            self::assertNotSame('', $entry['context']['exception']);
            self::assertStringNotContainsString('secret123', $raw);
        } finally {
            Carbon::setTestNow();
            $this->removeDirectory($basePath);
        }
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $userAgent = 'Mozilla/5.0', array $headers = []): ServerRequest
    {
        return new ServerRequest(
            method: 'GET',
            uri: '/post/article',
            headers: ['User-Agent' => $userAgent] + $headers,
        );
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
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
