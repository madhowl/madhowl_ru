<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\BookController;
use App\Controllers\SitemapController;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\Pagination\PaginationPresenter;
use App\Core\Schema;
use App\Core\Session;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Repositories\ArticleRepository;
use App\Repositories\BookChapterRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\PageRepository;
use App\Repositories\TagRepository;
use App\Repositories\ViewRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Services\ViewService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use Laminas\Diactoros\ServerRequest;
use League\Route\Http\Exception\NotFoundException;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class PublicBookHttpTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $siteConfig = [
        'name' => 'MADHOWL',
        'author' => 'madhowl.ru',
        'description' => 'Блог о разработке',
        'url' => 'https://example.com',
        'assets_base' => '',
    ];

    /** @var array<string, mixed> */
    private array $config;
    private int $userId;
    private int $categoryId;
    private int $tagId;

    protected function setUp(): void
    {
        $this->config = require dirname(__DIR__) . '/config/site.php';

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

        $user = User::query()->create([
            'name' => 'Михаил',
            'email' => 'author@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $this->userId = (int) $user->id;

        $category = Category::query()->create(['name' => 'PHP', 'slug' => 'php']);
        $this->categoryId = (int) $category->id;

        $tag = Tag::query()->create(['name' => 'Laravel', 'slug' => 'laravel']);
        $this->tagId = (int) $tag->id;
    }

    public function testBooksIndexShowsOnlyPublishedAndFiltersByType(): void
    {
        $book = $this->book('php-book', 'Руководство по PHP', BookType::Textbook, BookStatus::Published, Carbon::now()->subDay());
        $this->chapter($book->id, 'intro', 'Введение', 1);

        $this->book('draft', 'Черновик книги', BookType::Book, BookStatus::Draft, null);
        $this->book('future', 'Будущая книга', BookType::Book, BookStatus::Published, Carbon::now()->addDay());
        $this->book('archived', 'Архивная книга', BookType::Book, BookStatus::Archived, Carbon::now()->subDay());
        $trashed = $this->book('trashed', 'Удалённая книга', BookType::Book, BookStatus::Published, Carbon::now()->subDay());
        $trashed->delete();

        $response = $this->controller()->index(new ServerRequest(method: 'GET', uri: '/books'));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Руководство по PHP', $body);
        self::assertStringContainsString('Учебник', $body);
        self::assertStringContainsString('глав: 1', $body);
        self::assertStringContainsString('href="/books/php-book"', $body);
        self::assertStringNotContainsString('Черновик книги', $body);
        self::assertStringNotContainsString('Будущая книга', $body);
        self::assertStringNotContainsString('Архивная книга', $body);
        self::assertStringNotContainsString('Удалённая книга', $body);
        self::assertStringContainsString('<title>MADHOWL — Книги и учебники</title>', $body);
        self::assertStringContainsString('href="/books"', $body);
        self::assertStringContainsString('href="/books?type=book"', $body);
        self::assertStringContainsString('href="/books?type=textbook"', $body);

        $filtered = $this->controller()->index(new ServerRequest(
            method: 'GET',
            uri: '/books?type=book',
            queryParams: ['type' => 'book'],
        ));
        $filteredBody = (string) $filtered->getBody();

        self::assertSame(200, $filtered->getStatusCode());
        self::assertStringContainsString('Книги', $filteredBody);
        self::assertStringNotContainsString('Руководство по PHP', $filteredBody);
    }

    public function testPublishedBookCardAndChapterPage(): void
    {
        $book = $this->book('php-book', 'Руководство по PHP', BookType::Textbook, BookStatus::Published, Carbon::now()->subDay());
        $book->subtitle = 'От новичка до практика';
        $book->annotation = 'Подробный учебник о современном PHP.';
        $book->cover_path = 'images/posts/books/cover.jpg';
        $book->save();

        $first = $this->chapter($book->id, 'intro', 'Введение', 1);
        $first->content = '<p>Текст <strong>первой</strong> главы</p>';
        $first->save();
        $second = $this->chapter($book->id, 'basics', 'Основы', 2);
        $second->content = '<p>Текст второй главы</p>';
        $second->save();

        $show = $this->controller()->show(new ServerRequest(method: 'GET', uri: '/books/php-book'), ['slug' => 'php-book']);
        $showBody = (string) $show->getBody();

        self::assertSame(200, $show->getStatusCode());
        self::assertStringContainsString('<title>MADHOWL — Руководство по PHP</title>', $showBody);
        self::assertStringContainsString('Подробный учебник о современном PHP.', $showBody);
        self::assertStringContainsString('От новичка до практика', $showBody);
        self::assertStringContainsString('Михаил', $showBody);
        self::assertStringContainsString('href="/books/php-book/chapters/intro"', $showBody);
        self::assertStringContainsString('Читать с первой главы', $showBody);
        self::assertStringContainsString('href="/books/php-book/chapters/basics"', $showBody);
        self::assertStringContainsString('<link rel="canonical" href="https://example.com/books/php-book">', $showBody);
        self::assertStringContainsString('content="Подробный учебник о современном PHP."', $showBody);
        self::assertStringContainsString('https://example.com/images/posts/books/cover.jpg', $showBody);
        self::assertStringContainsString('"@type":"Book"', $showBody);

        $chapter = $this->controller()->chapter(
            new ServerRequest(method: 'GET', uri: '/books/php-book/chapters/basics'),
            ['bookSlug' => 'php-book', 'chapterSlug' => 'basics'],
        );
        $chapterBody = (string) $chapter->getBody();

        self::assertSame(200, $chapter->getStatusCode());
        self::assertStringContainsString('Основы', $chapterBody);
        self::assertStringContainsString('<p>Текст второй главы</p>', $chapterBody);
        self::assertStringContainsString('href="/books/php-book/chapters/intro"', $chapterBody);
        self::assertStringContainsString('rel="prev"', $chapterBody);
        self::assertStringContainsString('<link rel="canonical" href="https://example.com/books/php-book/chapters/basics">', $chapterBody);
        self::assertStringContainsString('"@type":"Chapter"', $chapterBody);
        self::assertStringContainsString('prism-bundle.min.js', $chapterBody);
        self::assertStringContainsString('/assets/js/article.js', $chapterBody);
        self::assertStringContainsString('aria-current="page"', $chapterBody);
        self::assertStringContainsString('https://example.com/books/php-book', $chapterBody);
    }

    public function testUnpublishedOrDeletedBooksAndChaptersReturnNotFound(): void
    {
        $draft = $this->book('draft', 'Черновик', BookType::Book, BookStatus::Draft, null);
        $this->chapter($draft->id, 'draft-chapter', 'Глава черновика', 1);

        $future = $this->book('future', 'Будущая', BookType::Book, BookStatus::Published, Carbon::now()->addDay());
        $this->chapter($future->id, 'future-chapter', 'Глава будущей', 1);

        $archived = $this->book('archived', 'Архив', BookType::Book, BookStatus::Archived, Carbon::now()->subDay());
        $this->chapter($archived->id, 'archived-chapter', 'Глава архива', 1);

        $deleted = $this->book('deleted', 'Удалённая', BookType::Book, BookStatus::Published, Carbon::now()->subDay());
        $this->chapter($deleted->id, 'deleted-chapter', 'Глава удалённой', 1);
        $deleted->delete();

        foreach (['draft', 'future', 'archived', 'deleted', 'missing'] as $slug) {
            try {
                $this->controller()->show(new ServerRequest(method: 'GET', uri: '/books/' . $slug), ['slug' => $slug]);
                self::fail('Ожидалось 404 для книги ' . $slug);
            } catch (NotFoundException) {
                self::addToAssertionCount(1);
            }
        }

        $cases = [
            ['draft', 'draft-chapter'],
            ['future', 'future-chapter'],
            ['archived', 'archived-chapter'],
            ['deleted', 'deleted-chapter'],
        ];

        foreach ($cases as [$bookSlug, $chapterSlug]) {
            try {
                $this->controller()->chapter(
                    new ServerRequest(method: 'GET', uri: '/books/' . $bookSlug . '/chapters/' . $chapterSlug),
                    ['bookSlug' => $bookSlug, 'chapterSlug' => $chapterSlug],
                );
                self::fail('Ожидалось 404 для главы ' . $chapterSlug);
            } catch (NotFoundException) {
                self::addToAssertionCount(1);
            }
        }

        $published = $this->book('published', 'Опубликованная', BookType::Book, BookStatus::Published, Carbon::now()->subDay());
        $this->chapter($published->id, 'real', 'Реальная', 1);

        $this->expectException(NotFoundException::class);

        $this->controller()->chapter(
            new ServerRequest(method: 'GET', uri: '/books/published/chapters/missing'),
            ['bookSlug' => 'published', 'chapterSlug' => 'missing'],
        );
    }

    public function testSitemapIncludesBooksChaptersAndExcludesDrafts(): void
    {
        $book = $this->book('published-book', 'Опубликованная книга', BookType::Book, BookStatus::Published, Carbon::now()->subDay());
        $this->chapter($book->id, 'intro', 'Введение', 1);
        $this->book('draft-book', 'Черновик', BookType::Book, BookStatus::Draft, null);

        $controller = new SitemapController(
            new ArticleRepository(),
            new BookRepository(),
            new PageRepository(),
            new CategoryService(new CategoryRepository()),
            new TagRepository(),
            $this->frontView(),
            new SeoService($this->siteConfig),
        );

        $response = $controller->sitemap(new ServerRequest(method: 'GET', uri: '/sitemap.xml'));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<loc>https://example.com/books</loc>', $body);
        self::assertStringContainsString('<loc>https://example.com/books/published-book</loc>', $body);
        self::assertStringContainsString('<loc>https://example.com/books/published-book/chapters/intro</loc>', $body);
        self::assertStringNotContainsString('/books/draft-book', $body);
    }

    public function testSiteConfigContainsBooksInNavigationFooterAndAdmin(): void
    {
        $nav = $this->config['nav'];
        $footer = $this->config['footer_links'];
        $admin = $this->config['admin_nav'];

        self::assertContains(['key' => 'books', 'label' => 'Книги', 'url' => '/books'], $nav);
        self::assertContains(['label' => 'Книги', 'url' => '/books'], $footer);
        self::assertContains(
            ['key' => 'books', 'label' => 'Книги', 'url' => '/admin/books', 'icon' => 'bi-book'],
            $admin,
        );
    }

    private function controller(): BookController
    {
        return new BookController(
            new BookRepository(),
            new BookChapterRepository(),
            new PaginationPresenter(),
            new CategoryService(new CategoryRepository()),
            new TagRepository(),
            $this->frontView(),
            new SeoService($this->siteConfig),
            new ViewService(new ViewRepository()),
        );
    }

    private function frontView(): FrontView
    {
        $session = new Session();
        $flash = new Flash($session);
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__) . '/templates'), [
            'cache' => false,
            'debug' => false,
        ]);
        $twig->addGlobal('site', $this->siteConfig);
        $twig->addGlobal('assets_base', '');
        $twig->addGlobal('year', 2026);
        $twig->addGlobal('default_description', 'Блог о разработке');
        $twig->addGlobal('nav', $this->config['nav']);
        $twig->addGlobal('socials', []);
        $twig->addGlobal('contacts', []);
        $twig->addGlobal('footer_pages', []);
        $twig->addGlobal('footer_links', $this->config['footer_links']);
        $twig->addGlobal('admin_nav', $this->config['admin_nav']);
        $twig->addGlobal('rss_url', '/rss.xml');
        $twig->addGlobal('csrf_token', (new Csrf($session))->token());
        $twig->addGlobal('csp_nonce', 'nonce');
        $twig->addGlobal('flash', $flash);
        $twig->addGlobal('current_user', null);

        return new FrontView($twig);
    }

    private function book(
        string $slug,
        string $title,
        BookType $type,
        BookStatus $status,
        ?Carbon $publishedAt,
    ): Book {
        return Book::query()->create([
            'type' => $type,
            'author_id' => $this->userId,
            'title' => $title,
            'slug' => $slug,
            'status' => $status,
            'published_at' => $publishedAt,
        ]);
    }

    private function chapter(int $bookId, string $slug, string $title, int $sortOrder): BookChapter
    {
        return BookChapter::query()->create([
            'book_id' => $bookId,
            'title' => $title,
            'slug' => $slug,
            'content' => '<p>Текст главы</p>',
            'sort_order' => $sortOrder,
        ]);
    }
}
