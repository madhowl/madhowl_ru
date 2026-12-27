<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\BookController;
use App\Controllers\PostController;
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
use App\Models\User;
use App\Models\ViewTarget;
use App\Repositories\ArticleRepository;
use App\Repositories\BookChapterRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\TagRepository;
use App\Repositories\ViewRepository;
use App\Services\CategoryService;
use App\Services\SeoService;
use App\Services\ViewService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class PublicViewsHttpTest extends TestCase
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
    private ViewRepository $viewRepository;
    private User $user;
    private Category $category;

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
        $_SESSION = [];

        $this->viewRepository = new ViewRepository();

        $this->user = User::query()->create([
            'name' => 'Михаил',
            'email' => 'author@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);

        $this->category = Category::query()->create(['name' => 'PHP', 'slug' => 'php']);
    }

    public function testArticleViewsAreCountedOncePerSessionAndIgnoreBotsAndPrefetch(): void
    {
        $article = Article::query()->create([
            'author_id' => $this->user->id,
            'title' => 'Статья о просмотрах',
            'slug' => 'views-article',
            'content' => '<p>Текст статьи</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        $article->categories()->attach($this->category->id);

        $controller = $this->postController();
        $request = $this->request('/post/views-article');

        $response = $controller->show($request, ['slug' => 'views-article']);
        self::assertSame(200, $response->getStatusCode());

        $controller->show($request, ['slug' => 'views-article']);

        self::assertSame(
            [(int) $article->id => 1],
            $this->viewRepository->totalsFor(ViewTarget::Article, [(int) $article->id]),
        );

        $controller->show(
            $this->request('/post/views-article', ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']),
            ['slug' => 'views-article'],
        );
        $controller->show(
            $this->request('/post/views-article', ['Sec-Purpose' => 'prefetch;prerender']),
            ['slug' => 'views-article'],
        );

        self::assertSame(
            [(int) $article->id => 1],
            $this->viewRepository->totalsFor(ViewTarget::Article, [(int) $article->id]),
        );

        $_SESSION = [];
        $controller->show($this->request('/post/views-article'), ['slug' => 'views-article']);

        self::assertSame(
            [(int) $article->id => 2],
            $this->viewRepository->totalsFor(ViewTarget::Article, [(int) $article->id]),
        );
    }

    public function testBookAndChapterViewsAreCountedSeparately(): void
    {
        $book = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $this->user->id,
            'title' => 'Книга о просмотрах',
            'slug' => 'views-book',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        $chapter = BookChapter::query()->create([
            'book_id' => $book->id,
            'title' => 'Первая глава',
            'slug' => 'first-chapter',
            'content' => '<p>Текст главы</p>',
            'sort_order' => 1,
        ]);

        $controller = $this->bookController();

        $controller->show($this->request('/books/views-book'), ['slug' => 'views-book']);
        $controller->chapter(
            $this->request('/books/views-book/chapters/first-chapter'),
            ['bookSlug' => 'views-book', 'chapterSlug' => 'first-chapter'],
        );
        $controller->chapter(
            $this->request('/books/views-book/chapters/first-chapter'),
            ['bookSlug' => 'views-book', 'chapterSlug' => 'first-chapter'],
        );

        self::assertSame(
            [(int) $book->id => 1],
            $this->viewRepository->totalsFor(ViewTarget::Book, [(int) $book->id]),
        );
        self::assertSame(
            [(int) $chapter->id => 1],
            $this->viewRepository->totalsFor(ViewTarget::Chapter, [(int) $chapter->id]),
        );
    }

    private function postController(): PostController
    {
        return new PostController(
            new ArticleRepository(),
            new CategoryService(new CategoryRepository()),
            new TagRepository(),
            $this->frontView(),
            new SeoService($this->siteConfig),
            new ViewService($this->viewRepository),
        );
    }

    private function bookController(): BookController
    {
        return new BookController(
            new BookRepository(),
            new BookChapterRepository(),
            new PaginationPresenter(),
            new CategoryService(new CategoryRepository()),
            new TagRepository(),
            $this->frontView(),
            new SeoService($this->siteConfig),
            new ViewService($this->viewRepository),
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(string $uri, array $headers = []): ServerRequest
    {
        return new ServerRequest(
            method: 'GET',
            uri: $uri,
            headers: ['User-Agent' => 'Mozilla/5.0'] + $headers,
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
}
