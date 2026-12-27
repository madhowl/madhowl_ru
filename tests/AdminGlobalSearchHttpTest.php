<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\GlobalSearchController;
use App\Core\Flash;
use App\Core\LoginThrottle;
use App\Core\Schema;
use App\Core\Session;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\Category;
use App\Models\Page;
use App\Models\Tag;
use App\Models\User;
use App\Repositories\AdminSearchRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\UserRepository;
use App\Services\AdminSearchService;
use App\Services\AuthService;
use App\Services\CategoryService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class AdminGlobalSearchHttpTest extends TestCase
{
    private string $throttleDir;
    private Session $session;
    private UserRepository $users;
    private int $userId;

    protected function setUp(): void
    {
        $this->throttleDir = sys_get_temp_dir() . '/mvc-admin-search-throttle-' . bin2hex(random_bytes(6));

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

        $this->users = new UserRepository();
        $user = new User([
            'name' => 'Администратор',
            'email' => 'admin@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $this->users->save($user);
        $this->userId = (int) $user->id;
        $_SESSION['auth_user_id'] = $this->userId;

        $this->session = new Session();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];

        if (is_dir($this->throttleDir)) {
            foreach (glob($this->throttleDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->throttleDir);
        }
    }

    public function testSearchGroupsResultsStatusesTrashAndLinks(): void
    {
        $rootCategory = Category::query()->create([
            'name' => 'PHP',
            'slug' => 'php',
            'sort_order' => 1,
        ]);
        Category::query()->create([
            'name' => 'Laravel PHP',
            'slug' => 'laravel',
            'parent_id' => $rootCategory->id,
            'sort_order' => 2,
        ]);
        Tag::query()->create(['name' => 'PHP тег', 'slug' => 'php-tag']);

        $this->article('live-php', 'Живая статья про PHP', ArticleStatus::Published, Carbon::now()->subDay());
        $draft = $this->article('draft-php', 'Черновик про PHP', ArticleStatus::Draft, null);
        $trashed = $this->article('trash-php', 'Удалённая статья про PHP', ArticleStatus::Draft, null);
        $trashed->delete();

        $book = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $this->userId,
            'title' => 'Книга про PHP',
            'slug' => 'php-book',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        BookChapter::query()->create([
            'book_id' => $book->id,
            'title' => 'Глава про PHP',
            'slug' => 'php-chapter',
            'content' => '<p>Текст</p>',
            'sort_order' => 1,
        ]);
        $scheduledBook = Book::query()->create([
            'type' => BookType::Textbook,
            'author_id' => $this->userId,
            'title' => 'Будущий учебник PHP',
            'slug' => 'php-scheduled',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->addDay(),
        ]);
        BookChapter::query()->create([
            'book_id' => $scheduledBook->id,
            'title' => 'Будущая глава PHP',
            'slug' => 'php-scheduled-chapter',
            'content' => '<p>Текст</p>',
            'sort_order' => 1,
        ]);

        Page::query()->create([
            'title' => 'Страница про PHP',
            'slug' => 'php-page',
            'content' => '<p>Текст</p>',
            'show_in_footer' => true,
            'sort_order' => 1,
        ]);
        $trashedPage = Page::query()->create([
            'title' => 'Удалённая страница PHP',
            'slug' => 'php-page-trash',
            'content' => '<p>Текст</p>',
            'show_in_footer' => false,
            'sort_order' => 2,
        ]);
        $trashedPage->delete();

        $response = $this->request('PHP');
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('action="/admin/search"', $body);
        self::assertStringContainsString('id="adminTopbarSearch"', $body);
        self::assertStringContainsString('id="adminSearchQuery"', $body);
        self::assertStringContainsString('value="PHP"', $body);
        self::assertStringContainsString('Статьи', $body);
        self::assertStringContainsString('Книги', $body);
        self::assertStringContainsString('Главы', $body);
        self::assertStringContainsString('Страницы', $body);
        self::assertStringContainsString('Категории', $body);
        self::assertStringContainsString('Теги', $body);

        self::assertStringContainsString('Живая статья про PHP', $body);
        self::assertStringContainsString('/admin/articles/', $body);
        self::assertStringContainsString('/edit"', $body);
        self::assertStringContainsString('/post/live-php', $body);
        self::assertStringContainsString('Черновик про PHP', $body);
        self::assertStringContainsString('/admin/articles/' . $draft->id . '/preview', $body);
        self::assertStringContainsString('Удалённая статья про PHP', $body);
        self::assertStringContainsString('В корзине', $body);
        self::assertStringNotContainsString('/post/trash-php', $body);

        self::assertStringContainsString('Книга про PHP', $body);
        self::assertStringContainsString('/books/php-book', $body);
        self::assertStringContainsString('Будущий учебник PHP', $body);
        self::assertStringContainsString('Запланирована', $body);
        self::assertStringContainsString('/admin/books/' . $scheduledBook->id . '/preview', $body);
        self::assertStringContainsString('Глава про PHP', $body);
        self::assertStringContainsString('/books/php-book/chapters/php-chapter', $body);
        self::assertStringContainsString('Будущая глава PHP', $body);

        self::assertStringContainsString('Страница про PHP', $body);
        self::assertStringContainsString('/pages/php-page', $body);
        self::assertStringContainsString('Удалённая страница PHP', $body);
        self::assertStringNotContainsString('/pages/php-page-trash', $body);

        self::assertStringContainsString('PHP тег', $body);
        self::assertStringContainsString('/admin/tags/', $body);
        self::assertStringContainsString('/tags/php-tag', $body);
        self::assertStringContainsString('/categories/php', $body);
        self::assertStringContainsString('/categories/php/laravel', $body);
    }

    public function testEscapesLikeWildcardsAndRendersEscapedQuery(): void
    {
        $this->article('discount-exact', 'Скидка 100% на PHP', ArticleStatus::Published, Carbon::now()->subDay());
        $this->article('discount-other', 'Скидка 1000 на PHP', ArticleStatus::Published, Carbon::now()->subDay());
        $this->article('underscore', 'Подчёркивание_тут', ArticleStatus::Published, Carbon::now()->subDay());
        $this->article('plain', 'Обычная статья', ArticleStatus::Published, Carbon::now()->subDay());

        $percent = $this->request('100%');
        $percentBody = (string) $percent->getBody();

        self::assertSame(200, $percent->getStatusCode());
        self::assertStringContainsString('Скидка 100% на PHP', $percentBody);
        self::assertStringNotContainsString('Скидка 1000 на PHP', $percentBody);
        self::assertStringNotContainsString('Обычная статья', $percentBody);

        $underscore = $this->request('_');
        $underscoreBody = (string) $underscore->getBody();

        self::assertStringContainsString('Подчёркивание_тут', $underscoreBody);
        self::assertStringNotContainsString('Обычная статья', $underscoreBody);
        self::assertStringNotContainsString('Скидка 1000 на PHP', $underscoreBody);

        $xss = $this->request('<script>alert(1)</script>');
        $xssBody = (string) $xss->getBody();

        self::assertSame(200, $xss->getStatusCode());
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $xssBody);
        self::assertStringNotContainsString('<script>alert(1)</script>', $xssBody);
        self::assertStringContainsString('ничего не найдено', $xssBody);
    }

    public function testEmptyQueryShowsPrompt(): void
    {
        $this->article('any', 'Любая статья', ArticleStatus::Published, Carbon::now()->subDay());

        $response = $this->request('   ');
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Введите запрос', $body);
        self::assertStringNotContainsString('Любая статья', $body);
        self::assertStringContainsString('Поиск', $body);
    }

    public function testSearchDoesNotHaveNPlusOneQueries(): void
    {
        $books = [];
        for ($i = 1; $i <= 3; $i++) {
            $books[] = Book::query()->create([
                'type' => BookType::Book,
                'author_id' => $this->userId,
                'title' => 'Книга ' . $i,
                'slug' => 'book-' . $i,
                'status' => BookStatus::Published,
                'published_at' => Carbon::now()->subDay(),
            ]);
        }

        for ($i = 1; $i <= 8; $i++) {
            $book = $books[$i % count($books)];
            BookChapter::query()->create([
                'book_id' => $book->id,
                'title' => 'Глава с меткой поиска ' . $i,
                'slug' => 'chapter-' . $i,
                'content' => '<p>Текст</p>',
                'sort_order' => $i,
            ]);
        }

        $connection = Capsule::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $result = $this->searchService()->search('меткой поиска', 20);

        $queries = $connection->getQueryLog();
        $connection->disableQueryLog();

        self::assertCount(8, $result['groups'][2]['items']);

        foreach ($result['groups'][2]['items'] as $item) {
            self::assertStringContainsString('Книга ', $item['meta']);
        }

        self::assertLessThanOrEqual(8, count($queries));
    }

    private function article(
        string $slug,
        string $title,
        ArticleStatus $status,
        ?Carbon $publishedAt,
    ): Article {
        return Article::query()->create([
            'author_id' => $this->userId,
            'title' => $title,
            'slug' => $slug,
            'content' => '<p>Текст</p>',
            'status' => $status,
            'published_at' => $publishedAt,
        ]);
    }

    private function searchService(): AdminSearchService
    {
        return new AdminSearchService(
            new AdminSearchRepository(),
            new CategoryService(new CategoryRepository()),
        );
    }

    private function request(string $query): \Psr\Http\Message\ResponseInterface
    {
        $controller = new GlobalSearchController(
            new AuthService($this->session, $this->users, new LoginThrottle($this->throttleDir)),
            new Flash($this->session),
            $this->frontView(),
            $this->searchService(),
        );

        return $controller->index(new ServerRequest(
            queryParams: ['q' => $query],
        ));
    }

    private function frontView(): FrontView
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__) . '/templates'), [
            'cache' => false,
            'debug' => false,
        ]);
        $twig->addGlobal('site', [
            'name' => 'Тестовый блог',
            'author' => 'Автор',
            'description' => 'Описание блога',
            'url' => 'https://example.com',
        ]);
        $twig->addGlobal('assets_base', '');
        $twig->addGlobal('year', 2026);
        $twig->addGlobal('default_description', 'Описание блога');
        $twig->addGlobal('nav', []);
        $twig->addGlobal('socials', []);
        $twig->addGlobal('footer_links', []);
        $twig->addGlobal('admin_nav', []);
        $twig->addGlobal('rss_url', '/rss.xml');
        $twig->addGlobal('csrf_token', 'token');
        $twig->addGlobal('csp_nonce', 'nonce');
        $twig->addGlobal('flash', new Flash($this->session));
        $twig->addGlobal('current_user', null);

        return new FrontView($twig);
    }
}
