<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\DashboardController;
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
use App\Models\ContentView;
use App\Models\User;
use App\Models\ViewTarget;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\TagRepository;
use App\Repositories\UserRepository;
use App\Repositories\ViewRepository;
use App\Services\AuthService;
use App\Services\ViewService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class AdminDashboardHttpTest extends TestCase
{
    private string $throttleDir;
    private Session $session;
    private UserRepository $users;
    private int $userId;

    protected function setUp(): void
    {
        $this->throttleDir = sys_get_temp_dir() . '/mvc-admin-dashboard-throttle-' . bin2hex(random_bytes(6));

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

    public function testDashboardShowsViewStatisticsChartAndTopContent(): void
    {
        $article = Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Популярная статья',
            'slug' => 'popular-article',
            'content' => '<p>Текст статьи</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        $book = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $this->userId,
            'title' => 'Популярная книга',
            'slug' => 'popular-book',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        $chapter = BookChapter::query()->create([
            'book_id' => $book->id,
            'title' => 'Популярная глава',
            'slug' => 'popular-chapter',
            'content' => '<p>Текст главы</p>',
            'sort_order' => 1,
        ]);

        $draftBook = Book::query()->create([
            'type' => BookType::Textbook,
            'author_id' => $this->userId,
            'title' => 'Книга в работе',
            'slug' => 'draft-book',
            'status' => BookStatus::Draft,
            'published_at' => null,
        ]);
        BookChapter::query()->create([
            'book_id' => $draftBook->id,
            'title' => 'Черновая глава',
            'slug' => 'draft-chapter',
            'content' => '<p>Черновик</p>',
            'sort_order' => 1,
        ]);

        $archivedBook = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $this->userId,
            'title' => 'Архивная книга',
            'slug' => 'archived-book',
            'status' => BookStatus::Archived,
            'published_at' => null,
        ]);
        BookChapter::query()->create([
            'book_id' => $archivedBook->id,
            'title' => 'Архивная глава',
            'slug' => 'archived-chapter',
            'content' => '<p>Архив</p>',
            'sort_order' => 1,
        ]);

        $trashedBook = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $this->userId,
            'title' => 'Удалённая книга',
            'slug' => 'trashed-book',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        BookChapter::query()->create([
            'book_id' => $trashedBook->id,
            'title' => 'Удалённая глава',
            'slug' => 'trashed-chapter',
            'content' => '<p>Корзина</p>',
            'sort_order' => 1,
        ]);
        $trashedBook->delete();

        $scheduledArticle = Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Запланированная статья',
            'slug' => 'scheduled-article',
            'content' => '<p>Будущая статья</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->addDays(2),
        ]);
        $scheduledBook = Book::query()->create([
            'type' => BookType::Textbook,
            'author_id' => $this->userId,
            'title' => 'Запланированная книга',
            'slug' => 'scheduled-book',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->addDays(3),
        ]);

        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $article->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 6,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Book,
            'viewable_id' => (int) $book->id,
            'viewed_on' => Carbon::now()->subDay()->toDateString(),
            'view_count' => 4,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Chapter,
            'viewable_id' => (int) $chapter->id,
            'viewed_on' => Carbon::now()->subDays(2)->toDateString(),
            'view_count' => 2,
        ]);

        $controller = new DashboardController(
            new AuthService($this->session, $this->users, new LoginThrottle($this->throttleDir)),
            new Flash($this->session),
            $this->frontView(),
            new ArticleRepository(),
            new BookRepository(),
            new CategoryRepository(),
            new TagRepository(),
            new ViewService(new ViewRepository()),
        );

        $response = $controller->index();
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Всего статей', $body);
        self::assertStringContainsString('Статей опубликовано', $body);
        self::assertStringContainsString('Статей в черновиках', $body);
        self::assertStringContainsString('Всего книг', $body);
        self::assertStringContainsString('Книг опубликовано', $body);
        self::assertStringContainsString('Книг в черновиках', $body);
        self::assertStringContainsString('Глав в книгах', $body);
        self::assertStringContainsString('Просмотры книг', $body);
        self::assertStringContainsString('Просмотры глав', $body);
        self::assertMatchesRegularExpression('/Всего книг<\/div>\s*<p class="stat-value">4<\/p>/', $body);
        self::assertMatchesRegularExpression('/Книг опубликовано<\/div>\s*<p class="stat-value">1<\/p>/', $body);
        self::assertMatchesRegularExpression('/Книг в черновиках<\/div>\s*<p class="stat-value">1<\/p>/', $body);
        self::assertMatchesRegularExpression('/Глав в книгах<\/div>\s*<p class="stat-value">3<\/p>/', $body);
        self::assertMatchesRegularExpression('/Просмотры книг<\/div>\s*<p class="stat-value">4<\/p>/', $body);
        self::assertMatchesRegularExpression('/Просмотры глав<\/div>\s*<p class="stat-value">2<\/p>/', $body);
        self::assertStringContainsString('/admin/books?status=published', $body);
        self::assertStringContainsString('/admin/books?status=draft', $body);
        self::assertStringContainsString('Всего просмотров', $body);
        self::assertStringContainsString('Просмотров за 30 дней', $body);
        self::assertStringContainsString('stat-value">12</p>', $body);
        self::assertStringContainsString('Просмотры за 14 дней', $body);
        self::assertStringContainsString('Топ материалов за 30 дней', $body);
        self::assertStringContainsString('Публикации за 14 дней', $body);
        self::assertStringContainsString('Популярная статья', $body);
        self::assertStringContainsString('/admin/articles/' . $article->id . '/edit', $body);
        self::assertStringContainsString('Популярная книга', $body);
        self::assertStringContainsString('/admin/books/' . $book->id . '/edit', $body);
        self::assertStringContainsString('Популярная глава', $body);
        self::assertStringContainsString('/admin/books/' . $book->id . '/chapters/' . $chapter->id . '/edit', $body);
        self::assertStringContainsString('title="' . Carbon::now()->format('d.m') . ': 6"', $body);
        self::assertStringContainsString('Запланировано', $body);
        self::assertStringContainsString('Запланированная статья', $body);
        self::assertStringContainsString('/admin/articles/' . $scheduledArticle->id . '/edit', $body);
        self::assertStringContainsString('Запланированная книга', $body);
        self::assertStringContainsString('/admin/books/' . $scheduledBook->id . '/edit', $body);
        self::assertStringContainsString('/admin/articles?status=scheduled', $body);
        self::assertStringContainsString('/admin/books?status=scheduled', $body);
        self::assertStringContainsString('Быстрые действия', $body);
        self::assertStringContainsString('aria-label="Быстрые действия"', $body);
        self::assertStringContainsString('href="/admin/articles/create"', $body);
        self::assertStringContainsString('href="/admin/books/create"', $body);
        self::assertStringContainsString('href="/admin/pages/create"', $body);
        self::assertStringContainsString('Новая статья', $body);
        self::assertStringContainsString('Новая книга', $body);
        self::assertStringContainsString('Новая страница', $body);
    }

    public function testDashboardRendersAccessibleFlashAndSharedScripts(): void
    {
        $flash = new Flash($this->session);
        $flash->add('error', 'Опасное действие не выполнено.');
        $flash->add('success', 'Материал сохранён.');

        $controller = new DashboardController(
            new AuthService($this->session, $this->users, new LoginThrottle($this->throttleDir)),
            $flash,
            $this->frontView(),
            new ArticleRepository(),
            new BookRepository(),
            new CategoryRepository(),
            new TagRepository(),
            new ViewService(new ViewRepository()),
        );

        $response = $controller->index();
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('aria-live="polite" aria-atomic="true"', $body);
        self::assertStringContainsString('class="alert alert-danger alert-dismissible fade show" role="alert"', $body);
        self::assertStringNotContainsString('alert-error', $body);
        self::assertStringContainsString('Опасное действие не выполнено.', $body);
        self::assertStringContainsString('class="alert alert-success alert-dismissible fade show" role="status"', $body);
        self::assertStringContainsString('Материал сохранён.', $body);

        $confirmPos = strpos($body, '/assets/js/confirm-actions.js');
        $bulkPos = strpos($body, '/assets/js/admin-bulk.js');
        $dashboardPos = strpos($body, '/assets/js/dashboard.js');

        self::assertNotFalse($confirmPos);
        self::assertNotFalse($bulkPos);
        self::assertNotFalse($dashboardPos);
        self::assertLessThan($dashboardPos, $confirmPos);
        self::assertLessThan($dashboardPos, $bulkPos);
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
