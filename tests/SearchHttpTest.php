<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\SearchController;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\Pagination\PaginationPresenter;
use App\Core\Schema;
use App\Core\Session;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Repositories\CategoryRepository;
use App\Repositories\SearchRepository;
use App\Repositories\TagRepository;
use App\Services\CategoryService;
use App\Services\SearchService;
use App\Services\SeoService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class SearchHttpTest extends TestCase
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

        Category::query()->create(['name' => 'PHP', 'slug' => 'php']);
        Tag::query()->create(['name' => 'Laravel', 'slug' => 'laravel']);
    }

    public function testSearchReturnsPublishedArticlesBooksAndChaptersOnly(): void
    {
        $this->article('php-article', 'Статья про PHP', '<p>Текст статьи про PHP и Eloquent.</p>', ArticleStatus::Published, Carbon::now()->subDays(2));
        $book = $this->book('php-book', 'Учебник PHP', BookType::Textbook, BookStatus::Published, Carbon::now()->subDay());
        $book->annotation = 'Подробная аннотация про PHP.';
        $book->cover_path = 'images/posts/books/cover.jpg';
        $book->save();
        $this->chapter($book->id, 'php-chapter', 'Глава про PHP', '<p>Текст главы про PHP.</p>');

        $articleDraft = $this->article('php-draft', 'Черновик PHP', '<p>Черновик про PHP.</p>', ArticleStatus::Draft, null);
        $this->article('php-future', 'Будущая PHP статья', '<p>Будущий текст про PHP.</p>', ArticleStatus::Published, Carbon::now()->addDay());

        $draftBook = $this->book('php-draft-book', 'Черновик книги PHP', BookType::Book, BookStatus::Draft, null);
        $this->chapter($draftBook->id, 'php-draft-chapter', 'Черновик главы PHP', '<p>Текст про PHP.</p>');

        $futureBook = $this->book('php-future-book', 'Будущая книга PHP', BookType::Book, BookStatus::Published, Carbon::now()->addDay());
        $this->chapter($futureBook->id, 'php-future-chapter', 'Будущая глава PHP', '<p>Текст про PHP.</p>');

        $archivedBook = $this->book('php-archived-book', 'Архивная книга PHP', BookType::Book, BookStatus::Archived, Carbon::now()->subDay());
        $this->chapter($archivedBook->id, 'php-archived-chapter', 'Архивная глава PHP', '<p>Текст про PHP.</p>');

        $trashedBook = $this->book('php-trashed-book', 'Удалённая книга PHP', BookType::Book, BookStatus::Published, Carbon::now()->subDay());
        $this->chapter($trashedBook->id, 'php-trashed-chapter', 'Удалённая глава PHP', '<p>Текст про PHP.</p>');
        $trashedBook->delete();

        $publishedBook = $this->book('php-book-2', 'Книга с удалённой главой', BookType::Book, BookStatus::Published, Carbon::now()->subDay());
        $trashedChapter = $this->chapter($publishedBook->id, 'php-trashed-only', 'Удалённая глава PHP книги', '<p>Текст про PHP.</p>');
        $trashedChapter->delete();

        $response = $this->controller()->index(new ServerRequest(
            method: 'GET',
            uri: '/search?q=PHP',
            queryParams: ['q' => 'PHP'],
        ));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Найдено материалов: <strong>3</strong>', $body);
        self::assertStringContainsString('Статья про PHP', $body);
        self::assertStringContainsString('Учебник PHP', $body);
        self::assertStringContainsString('Глава про PHP', $body);
        self::assertStringContainsString('href="/post/php-article"', $body);
        self::assertStringContainsString('href="/books/php-book"', $body);
        self::assertStringContainsString('href="/books/php-book/chapters/php-chapter"', $body);
        self::assertStringContainsString('Глава', $body);
        self::assertStringContainsString('Учебник', $body);
        self::assertStringContainsString('<mark>PHP</mark>', $body);
        self::assertStringContainsString('/images/posts/books/cover.jpg', $body);
        self::assertStringContainsString('<i class="bi bi-book" aria-hidden="true"></i> Учебник PHP', $body);

        foreach ([
            'Черновик PHP',
            'Будущая PHP статья',
            'Черновик книги PHP',
            'Черновик главы PHP',
            'Будущая книга PHP',
            'Будущая глава PHP',
            'Архивная книга PHP',
            'Архивная глава PHP',
            'Удалённая книга PHP',
            'Удалённая глава PHP',
            'Книга с удалённой главой',
            'Удалённая глава PHP книги',
        ] as $hidden) {
            self::assertStringNotContainsString($hidden, $body);
        }

        self::assertStringNotContainsString('php-draft', $body);
        self::assertStringNotContainsString($articleDraft->slug, $body);
    }

    public function testSearchPaginationAndEscaping(): void
    {
        for ($index = 1; $index <= 11; $index++) {
            $this->article('search-' . $index, 'Поисковый материал ' . $index, '<p>Текст про поисковый запрос.</p>', ArticleStatus::Published, Carbon::now()->subMinutes($index));
        }

        $first = $this->controller()->index(new ServerRequest(
            method: 'GET',
            uri: '/search?q=поисковый',
            queryParams: ['q' => 'поисковый'],
        ));
        $firstBody = (string) $first->getBody();

        self::assertSame(200, $first->getStatusCode());
        self::assertStringContainsString('Найдено материалов: <strong>11</strong>', $firstBody);
        self::assertSame(10, substr_count($firstBody, '<article class="post-card search-result">'));
        self::assertStringContainsString('page=2', $firstBody);

        $second = $this->controller()->index(new ServerRequest(
            method: 'GET',
            uri: '/search?q=поисковый&page=2',
            queryParams: ['q' => 'поисковый', 'page' => '2'],
        ));
        $secondBody = (string) $second->getBody();

        self::assertSame(200, $second->getStatusCode());
        self::assertSame(1, substr_count($secondBody, '<article class="post-card search-result">'));
        self::assertStringContainsString('Поисковый материал 1', $secondBody);

        $short = $this->controller()->index(new ServerRequest(
            method: 'GET',
            uri: '/search?q=я',
            queryParams: ['q' => 'я'],
        ));
        self::assertStringContainsString('Введите минимум 2 символа, чтобы начать поиск.', (string) $short->getBody());

        $escaped = $this->controller()->index(new ServerRequest(
            method: 'GET',
            uri: '/search?q=php<script>',
            queryParams: ['q' => 'php<script>'],
        ));
        $escapedBody = (string) $escaped->getBody();

        self::assertStringNotContainsString('<script>', $escapedBody);
        self::assertStringContainsString('php&lt;script&gt;', $escapedBody);
    }

    private function controller(): SearchController
    {
        return new SearchController(
            new SearchRepository(),
            new PaginationPresenter(),
            new SearchService(),
            new CategoryService(new CategoryRepository()),
            new TagRepository(),
            $this->frontView(),
            new SeoService($this->siteConfig),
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

    private function article(string $slug, string $title, string $content, ArticleStatus $status, ?Carbon $publishedAt): Article
    {
        return Article::query()->create([
            'author_id' => $this->userId,
            'title' => $title,
            'slug' => $slug,
            'content' => $content,
            'status' => $status,
            'published_at' => $publishedAt,
        ]);
    }

    private function book(string $slug, string $title, BookType $type, BookStatus $status, ?Carbon $publishedAt): Book
    {
        return Book::query()->create([
            'type' => $type,
            'author_id' => $this->userId,
            'title' => $title,
            'slug' => $slug,
            'status' => $status,
            'published_at' => $publishedAt,
        ]);
    }

    private function chapter(int $bookId, string $slug, string $title, string $content): BookChapter
    {
        return BookChapter::query()->create([
            'book_id' => $bookId,
            'title' => $title,
            'slug' => $slug,
            'content' => $content,
            'sort_order' => 1,
        ]);
    }
}
