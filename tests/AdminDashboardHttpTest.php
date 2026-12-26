<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\DashboardController;
use App\Core\Flash;
use App\Core\LoginThrottle;
use App\Core\Schema;
use App\Core\Session;
use App\Models\AdminAction;
use App\Models\Article;
use App\Models\ArticleStatus;
use App\Models\Book;
use App\Models\BookChapter;
use App\Models\BookStatus;
use App\Models\BookType;
use App\Models\Category;
use App\Models\ContentView;
use App\Models\NotFoundLog;
use App\Models\RedirectRule;
use App\Models\Tag;
use App\Models\User;
use App\Models\UserRole;
use App\Models\ViewTarget;
use App\Repositories\AdminActionRepository;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\NotFoundLogRepository;
use App\Repositories\PageRepository;
use App\Repositories\RedirectRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\SystemStatusRepository;
use App\Repositories\TagRepository;
use App\Repositories\UserRepository;
use App\Repositories\ViewRepository;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\CoverImageService;
use App\Services\ImageOptimizationService;
use App\Services\MediaLibrarySummaryService;
use App\Services\MediaManagerService;
use App\Services\MediaMetadataService;
use App\Services\MediaReferenceService;
use App\Services\MediaThumbnailService;
use App\Services\MediaTrashService;
use App\Services\NotFoundLogService;
use App\Services\RedirectService;
use App\Services\SettingsService;
use App\Services\SystemCheckHistoryService;
use App\Services\SystemHealthService;
use App\Services\SystemStatusService;
use App\Services\TaskStatusService;
use App\Services\ViewService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class AdminDashboardHttpTest extends TestCase
{
    private string $projectDir;
    private string $throttleDir;
    private Session $session;
    private UserRepository $users;
    private int $userId;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-admin-dashboard-' . bin2hex(random_bytes(6));
        $this->throttleDir = sys_get_temp_dir() . '/mvc-admin-dashboard-throttle-' . bin2hex(random_bytes(6));

        foreach ([
            'public/images/posts',
            'public/uploads/editor',
            'storage/logs',
            'storage/cache/twig',
            'storage/cache/task-status',
            'storage/backups',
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
        $this->removeDirectory($this->projectDir);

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

        $controller = $this->controller();
        $response = $controller->index(new ServerRequest(method: 'GET', uri: '/admin'));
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
        self::assertStringContainsString('Просмотры за 30 дней', $body);
        self::assertStringContainsString('Топ материалов за 30 дней', $body);
        self::assertStringContainsString('title="Нет данных за предыдущий период">—</span>', $body);
        self::assertStringContainsString('Публикации за 30 дней', $body);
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

        $controller = $this->controller($flash);
        $response = $controller->index(new ServerRequest(method: 'GET', uri: '/admin'));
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

    public function testEditorDashboardShowsOnlyOwnContentViewsAndActions(): void
    {
        $editorId = $this->createUser('Редактор', 'editor@example.com', UserRole::Editor);
        $_SESSION['auth_user_id'] = $editorId;

        $ownArticle = Article::query()->create([
            'author_id' => $editorId,
            'title' => 'Статья редактора',
            'slug' => 'editor-article',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        Article::query()->create([
            'author_id' => $editorId,
            'title' => 'Черновик редактора',
            'slug' => 'editor-draft',
            'content' => '<p>Черновик</p>',
            'status' => ArticleStatus::Draft,
        ]);
        $foreignArticle = Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Статья администратора',
            'slug' => 'admin-article',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);

        $ownBook = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $editorId,
            'title' => 'Книга редактора',
            'slug' => 'editor-book',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        $ownChapter = BookChapter::query()->create([
            'book_id' => $ownBook->id,
            'title' => 'Глава редактора',
            'slug' => 'editor-chapter',
            'content' => '<p>Глава</p>',
            'sort_order' => 1,
        ]);
        $foreignBook = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $this->userId,
            'title' => 'Книга администратора',
            'slug' => 'admin-book',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        $foreignChapter = BookChapter::query()->create([
            'book_id' => $foreignBook->id,
            'title' => 'Глава администратора',
            'slug' => 'admin-chapter',
            'content' => '<p>Глава</p>',
            'sort_order' => 1,
        ]);

        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $ownArticle->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 5,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $foreignArticle->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 9,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Book,
            'viewable_id' => (int) $ownBook->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 3,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Book,
            'viewable_id' => (int) $foreignBook->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 7,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Chapter,
            'viewable_id' => (int) $ownChapter->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 2,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Chapter,
            'viewable_id' => (int) $foreignChapter->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 4,
        ]);

        $this->createAction($editorId, 'Редактор', 'editor@example.com', 'article.create', 'editor-action');
        $this->createAction($this->userId, 'Администратор', 'admin@example.com', 'article.create', 'admin-action');

        $response = $this->controller()->index(new ServerRequest(method: 'GET', uri: '/admin', queryParams: [
            'scope' => 'all',
        ]));
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Статья редактора', $body);
        self::assertStringContainsString('Черновик редактора', $body);
        self::assertStringContainsString('Книга редактора', $body);
        self::assertStringContainsString('Глава редактора', $body);
        self::assertStringContainsString('/admin/articles/' . $ownArticle->id . '/edit', $body);
        self::assertStringContainsString('/admin/books/' . $ownBook->id . '/edit', $body);
        self::assertStringContainsString('/admin/books/' . $ownBook->id . '/chapters/' . $ownChapter->id . '/edit', $body);
        self::assertMatchesRegularExpression('/Всего статей<\/div>\s*<p class="stat-value">2<\/p>/', $body);
        self::assertMatchesRegularExpression('/Статей опубликовано<\/div>\s*<p class="stat-value">1<\/p>/', $body);
        self::assertMatchesRegularExpression('/Всего книг<\/div>\s*<p class="stat-value">1<\/p>/', $body);
        self::assertMatchesRegularExpression('/Глав в книгах<\/div>\s*<p class="stat-value">1<\/p>/', $body);
        self::assertMatchesRegularExpression('/Всего просмотров<\/div>\s*<p class="stat-value">10<\/p>/', $body);
        self::assertMatchesRegularExpression('/Просмотры книг<\/div>\s*<p class="stat-value">3<\/p>/', $body);
        self::assertMatchesRegularExpression('/Просмотры глав<\/div>\s*<p class="stat-value">2<\/p>/', $body);

        self::assertStringNotContainsString('Статья администратора', $body);
        self::assertStringNotContainsString('Книга администратора', $body);
        self::assertStringNotContainsString('Глава администратора', $body);
        self::assertStringNotContainsString('admin-article', $body);
        self::assertStringNotContainsString('/admin/articles/' . $foreignArticle->id . '/edit', $body);
        self::assertStringNotContainsString('/admin/books/' . $foreignBook->id . '/edit', $body);
        self::assertStringNotContainsString('/admin/audit', $body);
        self::assertStringNotContainsString('Область дашборда', $body);
    }

    public function testAdminDashboardScopeSwitchesBetweenAllAndMine(): void
    {
        $otherId = $this->createUser('Второй автор', 'other@example.com', UserRole::Editor);
        $ownArticle = Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Моя статья',
            'slug' => 'my-article',
            'content' => '<p>Моя</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        $foreignArticle = Article::query()->create([
            'author_id' => $otherId,
            'title' => 'Чужая статья',
            'slug' => 'foreign-article',
            'content' => '<p>Чужая</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);

        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $ownArticle->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 4,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $foreignArticle->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 6,
        ]);

        $this->createAction($this->userId, 'Администратор', 'admin@example.com', 'article.publish', 'admin-action');
        $this->createAction($otherId, 'Второй автор', 'other@example.com', 'article.create', 'other-action');

        $allBody = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin'))
            ->getBody();

        self::assertStringContainsString('Моя статья', $allBody);
        self::assertStringContainsString('Чужая статья', $allBody);
        self::assertMatchesRegularExpression('/Всего статей<\/div>\s*<p class="stat-value">2<\/p>/', $allBody);
        self::assertMatchesRegularExpression('/Всего просмотров<\/div>\s*<p class="stat-value">10<\/p>/', $allBody);
        self::assertStringContainsString('admin-action', $allBody);
        self::assertStringContainsString('other-action', $allBody);
        self::assertStringContainsString('href="/admin?scope=mine"', $allBody);
        self::assertMatchesRegularExpression('/href="\/admin" class="filter-btn active" aria-current="page"/', $allBody);
        self::assertStringContainsString('href="/admin/audit"', $allBody);

        $mineBody = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin', queryParams: ['scope' => 'mine']))
            ->getBody();

        self::assertStringContainsString('Моя статья', $mineBody);
        self::assertStringNotContainsString('Чужая статья', $mineBody);
        self::assertMatchesRegularExpression('/Всего статей<\/div>\s*<p class="stat-value">1<\/p>/', $mineBody);
        self::assertMatchesRegularExpression('/Всего просмотров<\/div>\s*<p class="stat-value">4<\/p>/', $mineBody);
        self::assertStringContainsString('admin-action', $mineBody);
        self::assertStringNotContainsString('other-action', $mineBody);
        self::assertMatchesRegularExpression('/href="\/admin\?scope=mine" class="filter-btn active" aria-current="page"/', $mineBody);
    }

    public function testDashboardAttentionBlockListsIssuesAndRespectsScope(): void
    {
        $category = Category::query()->create([
            'name' => 'Пустая категория',
            'slug' => 'empty-category',
        ]);
        Tag::query()->create([
            'name' => 'Пустой тег',
            'slug' => 'empty-tag',
        ]);

        $staleDraft = Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Залежавшийся черновик',
            'slug' => 'stale-draft',
            'content' => '<p>Черновик</p>',
            'status' => ArticleStatus::Draft,
        ]);
        Article::query()->whereKey($staleDraft->id)->update([
            'updated_at' => Carbon::now()->subDays(20),
        ]);

        $overdueArticle = Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Просроченная статья',
            'slug' => 'overdue-article',
            'content' => '<p>Черновик</p>',
            'status' => ArticleStatus::Draft,
            'published_at' => Carbon::now()->subDay(),
        ]);

        $incompleteArticle = Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Неполная статья',
            'slug' => 'incomplete-article',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);

        $bookWithoutChapters = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $this->userId,
            'title' => 'Книга без глав',
            'slug' => 'book-without-chapters',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);

        $body = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin'))
            ->getBody();

        self::assertStringContainsString('Требует внимания', $body);
        self::assertStringContainsString('Старые черновики статей', $body);
        self::assertStringContainsString('Просроченные статьи', $body);
        self::assertStringContainsString('Статьи без категории', $body);
        self::assertStringContainsString('Статьи без обложки', $body);
        self::assertStringContainsString('Статьи без описания', $body);
        self::assertStringContainsString('Книги без активных глав', $body);
        self::assertStringContainsString('Пустые категории', $body);
        self::assertStringContainsString('Пустые теги', $body);
        self::assertStringContainsString('/admin/categories', $body);
        self::assertStringContainsString('/admin/tags', $body);
        self::assertStringContainsString('href="/admin/articles?status=draft"', $body);
        self::assertMatchesRegularExpression(
            '/data-attention="stale_article_drafts".*?<span class="badge-custom warning">1<\/span>/s',
            $body
        );
        self::assertMatchesRegularExpression(
            '/data-attention="articles_without_category".*?<span class="badge-custom warning">1<\/span>/s',
            $body
        );
        self::assertMatchesRegularExpression(
            '/data-attention="books_without_chapters".*?<span class="badge-custom danger">1<\/span>/s',
            $body
        );
        self::assertMatchesRegularExpression(
            '/data-attention="empty_categories".*?<span class="badge-custom warning">1<\/span>/s',
            $body
        );
        $attention = $this->section($body, 'attention', 'recent-actions');
        self::assertStringContainsString('href="/admin/articles/' . $staleDraft->id . '/edit"', $attention);
        self::assertStringContainsString('Открыть черновик', $attention);
        self::assertStringContainsString('action="/admin/articles/' . $overdueArticle->id . '/publish"', $attention);
        self::assertStringContainsString('<input type="hidden" name="_token" value="token">', $attention);
        self::assertStringContainsString('<input type="hidden" name="redirect" value="/admin">', $attention);
        self::assertStringContainsString(
            'data-confirm="Опубликовать статью «Просроченная статья» сейчас?"',
            $attention,
        );
        self::assertStringContainsString(
            'href="/admin/articles/' . $incompleteArticle->id . '/edit#cover"',
            $attention,
        );
        self::assertStringContainsString('Загрузить обложку', $attention);
        self::assertStringContainsString(
            'href="/admin/books/' . $bookWithoutChapters->id . '/chapters/create"',
            $attention,
        );
        self::assertStringContainsString('Добавить главу', $attention);
        self::assertStringContainsString('href="/admin/categories"', $attention);
        self::assertStringContainsString('href="/admin/tags"', $attention);
        self::assertStringContainsString('Открыть категории', $attention);
        self::assertStringNotContainsString('Всё в порядке: срочных задач нет.', $body);
        self::assertStringContainsString('id="attentionIndicator"', $body);
        self::assertStringContainsString('href="/admin#attention"', $body);
        self::assertSame(1, preg_match('/id="attentionIndicator" data-attention-count="(\d+)"/', $body, $matches));
        self::assertSame(substr_count($body, 'data-attention="'), (int) ($matches[1] ?? 0));

        $editorId = $this->createUser('Редактор', 'editor@example.com', UserRole::Editor);
        $_SESSION['auth_user_id'] = $editorId;

        $editorBody = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin'))
            ->getBody();

        self::assertStringContainsString('Всё в порядке: срочных задач нет.', $editorBody);
        self::assertStringNotContainsString('Пустые категории', $editorBody);
        self::assertStringNotContainsString('Пустые теги', $editorBody);
        self::assertStringNotContainsString('Залежавшийся черновик', $editorBody);
        self::assertStringNotContainsString('id="attentionIndicator"', $editorBody);
        self::assertNotNull($category->id);
    }

    public function testDashboardRangeAndTypeFiltersPreserveEachOther(): void
    {
        $article = Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Статья для фильтра',
            'slug' => 'filter-article',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);
        $book = Book::query()->create([
            'type' => BookType::Book,
            'author_id' => $this->userId,
            'title' => 'Книга для фильтра',
            'slug' => 'filter-book',
            'status' => BookStatus::Published,
            'published_at' => Carbon::now()->subDay(),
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
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 3,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $article->id,
            'viewed_on' => Carbon::now()->subDays(3)->toDateString(),
            'view_count' => 2,
        ]);

        $body = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin', queryParams: [
                'range' => '7',
                'scope' => 'mine',
                'type' => 'book',
            ]))
            ->getBody();

        self::assertStringContainsString('Последние 7 дней', $body);
        self::assertStringContainsString('Топ материалов за 7 дней', $body);
        self::assertMatchesRegularExpression('/href="\/admin\?range=7&amp;scope=mine&amp;type=book" class="filter-btn active" aria-current="page"/', $body);
        self::assertMatchesRegularExpression('/href="\/admin\?range=7&amp;scope=mine&amp;type=book" class="filter-btn active" aria-current="page"/', $body);
        self::assertMatchesRegularExpression('/href="\/admin\?range=7&amp;scope=mine&amp;type=book" class="filter-btn active" aria-current="page"/', $body);
        self::assertStringContainsString('href="/admin?range=14&amp;scope=mine&amp;type=book"', $body);
        self::assertStringContainsString('href="/admin?range=7&amp;scope=mine&amp;type=article"', $body);
        self::assertStringContainsString('href="/admin?range=7&amp;type=book"', $body);
        $bookTop = $this->section($body, 'top-materials', 'scheduled');
        self::assertStringNotContainsString('Статья для фильтра', $bookTop);
        self::assertStringContainsString('Книга для фильтра', $bookTop);

        $articleBody = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin', queryParams: [
                'range' => '7',
                'type' => 'article',
            ]))
            ->getBody();

        $articleTop = $this->section($articleBody, 'top-materials', 'scheduled');
        self::assertStringContainsString('Статья для фильтра', $articleTop);
        self::assertStringNotContainsString('Книга для фильтра', $articleTop);
    }

    public function testDashboardNormalizesInvalidFilterValuesAndShowsDeltas(): void
    {
        $article = Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Статья с динамикой',
            'slug' => 'delta-article',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);

        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $article->id,
            'viewed_on' => Carbon::now()->toDateString(),
            'view_count' => 6,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $article->id,
            'viewed_on' => Carbon::now()->subDays(9)->toDateString(),
            'view_count' => 4,
        ]);
        ContentView::query()->create([
            'viewable_type' => ViewTarget::Article,
            'viewable_id' => (int) $article->id,
            'viewed_on' => Carbon::now()->subDays(40)->toDateString(),
            'view_count' => 10,
        ]);

        $invalidBody = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin', queryParams: [
                'range' => '365',
                'scope' => 'foreign',
                'type' => 'video',
            ]))
            ->getBody();

        self::assertStringContainsString('Последние 30 дней', $invalidBody);
        self::assertStringNotContainsString('365', $invalidBody);
        self::assertStringNotContainsString('video', $invalidBody);
        self::assertMatchesRegularExpression('/href="\/admin" class="filter-btn active" aria-current="page"/', $invalidBody);
        self::assertStringContainsString('aria-label="Тип материалов в топе"', $invalidBody);
        self::assertStringContainsString('href="/admin?type=book"', $invalidBody);
        self::assertStringContainsString('Статья с динамикой', $invalidBody);

        $deltaBody = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin', queryParams: [
                'range' => '7',
            ]))
            ->getBody();

        self::assertStringContainsString('+50%', $deltaBody);
        self::assertStringContainsString('6 за период', $deltaBody);

        $noViewsBody = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin', queryParams: [
                'range' => '7',
                'type' => 'chapter',
                'scope' => 'mine',
            ]))
            ->getBody();

        self::assertStringContainsString('Просмотров пока нет.', $noViewsBody);
        self::assertStringContainsString('href="/admin?range=14&amp;scope=mine&amp;type=chapter"', $noViewsBody);
    }

    public function testAdminDashboardShowsMediaWidgetSystemSummaryNotFoundAndRedirects(): void
    {
        $this->placeImage('images/posts/used.png', 20, 10);
        $this->placeImage('images/posts/unused.png', 30, 10);
        $this->placeImage('uploads/editor/inline.png', 40, 10);

        Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Статья с медиа',
            'slug' => 'media-article',
            'content' => '<p><img src="/uploads/editor/inline.png"></p>',
            'cover_path' => 'images/posts/used.png',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);

        RedirectRule::query()->create([
            'source_path' => '/old-page',
            'target_url' => '/new-page',
            'status_code' => 301,
            'is_active' => true,
            'hits' => 7,
        ]);
        RedirectRule::query()->create([
            'source_path' => '/legacy-page',
            'target_url' => '/other-page',
            'status_code' => 302,
            'is_active' => false,
            'hits' => 2,
        ]);

        NotFoundLog::query()->create([
            'path' => '/missing-popular',
            'hits' => 9,
            'last_seen_at' => Carbon::now(),
        ]);
        NotFoundLog::query()->create([
            'path' => '/missing-rare',
            'hits' => 3,
            'last_seen_at' => Carbon::now()->subDay(),
        ]);

        file_put_contents(
            $this->projectDir . '/storage/logs/app-2026-12-25.log',
            json_encode([
                'timestamp' => '2026-12-25T10:15:00+00:00',
                'level' => 'error',
                'message' => 'Тестовая ошибка дашборда',
                'context' => [],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        $body = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin'))
            ->getBody();

        self::assertStringContainsString('id="media-library"', $body);
        self::assertStringContainsString('id="system-dynamics"', $body);
        self::assertStringContainsString('История системных проверок пока пуста', $body);
        self::assertStringContainsString('php bin/system-check.php', $body);
        self::assertStringContainsString('id="system-health"', $body);
        self::assertStringContainsString('id="systemHealthIndicator"', $body);
        self::assertStringContainsString('href="/admin#system-health"', $body);
        self::assertStringContainsString('href="/admin/media#upload"', $body);
        self::assertStringContainsString('href="/admin/tags/create"', $body);
        self::assertStringContainsString('href="/admin/categories/create"', $body);
        self::assertStringContainsString('href="/admin/audit"', $body);
        self::assertStringContainsString('href="/admin/system"', $body);

        self::assertStringContainsString('id="stat-group-content"', $body);
        self::assertStringContainsString('id="stat-group-audience"', $body);
        self::assertStringContainsString('id="stat-group-structure"', $body);
        self::assertStringContainsString('Контент', $body);
        self::assertStringContainsString('Аудитория', $body);
        self::assertStringContainsString('Структура', $body);

        $media = $this->section($body, 'media-library', 'system-summary');
        self::assertStringContainsString('Обложки', $media);
        self::assertStringContainsString('Изображения статей', $media);
        self::assertStringContainsString('href="/admin/media?scope=covers&amp;unused=1"', $media);
        self::assertStringContainsString('href="/admin/media?tab=trash"', $media);
        self::assertStringContainsString('href="/admin/media?scope=covers#upload"', $media);
        self::assertStringContainsString('Загрузить файл', $media);
        self::assertStringContainsString('action="/admin/media/summary/refresh"', $media);
        self::assertStringContainsString('id="media-summary-refresh"', $media);
        self::assertStringContainsString('Обновить сводку', $media);

        $system = $this->section($body, 'system-summary', 'not-found-summary');
        self::assertStringContainsString('Системная сводка', $system);
        self::assertStringContainsString('Кэш Twig', $system);
        self::assertStringContainsString('Тестовая ошибка дашборда', $system);
        self::assertStringContainsString('href="/admin/system"', $system);

        $notFound = $this->section($body, 'not-found-summary', 'redirects-summary');
        self::assertStringContainsString('/missing-popular', $notFound);
        self::assertStringContainsString('href="/admin/redirects?tab=404"', $notFound);
        self::assertStringContainsString('href="/admin/redirects/create?source_path=%2Fmissing-popular"', $notFound);
        self::assertLessThan(strpos($notFound, '/missing-rare'), strpos($notFound, '/missing-popular'));

        $redirects = substr($body, (int) strpos($body, 'id="redirects-summary"'));
        self::assertStringContainsString('/old-page', $redirects);
        self::assertStringContainsString('7 переходов', $redirects);
        self::assertStringContainsString('href="/admin/redirects/create"', $redirects);
    }

    public function testAdminDashboardShowsExtendedSystemSummaryOnlyForAdmin(): void
    {
        $backupPath = $this->projectDir . '/storage/backups/backup-20261220-120000.zip';
        file_put_contents($backupPath, str_repeat('z', 2048));
        touch($backupPath, Carbon::now()->subDays(4)->getTimestamp());

        $failedAt = Carbon::now()->subHours(2);
        $taskStatus = new TaskStatusService($this->projectDir);
        $taskStatus->failure(TaskStatusService::TASK_BACKUP, 'Сбой архивации', $failedAt, $failedAt);

        $body = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin'))
            ->getBody();

        $system = $this->section($body, 'system-summary', 'not-found-summary');
        self::assertStringContainsString('База данных', $system);
        self::assertStringContainsString('SQLite', $system);
        self::assertStringContainsString(':memory:', $system);
        self::assertStringContainsString('0 Б', $system);
        self::assertStringContainsString('Последний бэкап', $system);
        self::assertStringContainsString('backup-20261220-120000.zip', $system);
        self::assertStringContainsString('2 КБ', $system);
        self::assertStringContainsString('4 дн. назад', $system);
        self::assertStringContainsString('Всего: 1', $system);
        self::assertStringContainsString('Cron-задачи', $system);
        self::assertStringContainsString('Резервное копирование', $system);
        self::assertStringContainsString('Ошибка', $system);
        self::assertStringContainsString('Сбой архивации', $system);
        self::assertStringContainsString($failedAt->format('d.m.Y H:i:s'), $system);
        self::assertStringContainsString('Очистка корзины медиатеки', $system);
        self::assertStringContainsString('Нет данных', $system);
        self::assertStringContainsString('Права на запись', $system);
        self::assertStringContainsString('Проблемы прав на запись', $system);
        self::assertStringContainsString('public/uploads/thumbs', $system);
        self::assertStringContainsString('.env', $system);
        self::assertStringContainsString('Не найден', $system);
        self::assertStringContainsString('action="/admin/system/clear-cache"', $system);
        self::assertStringContainsString('<input type="hidden" name="_token" value="token">', $system);
        self::assertStringContainsString('Очистить кэш Twig', $system);
        self::assertStringContainsString('data-confirm="Очистить весь кэш Twig?', $system);

        $editorId = $this->createUser('Редактор', 'editor@example.com', UserRole::Editor);
        $_SESSION['auth_user_id'] = $editorId;

        $editorBody = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin'))
            ->getBody();

        self::assertStringNotContainsString('id="system-summary"', $editorBody);
        self::assertStringNotContainsString('id="system-dynamics"', $editorBody);
        self::assertStringNotContainsString('id="system-health"', $editorBody);
        self::assertStringNotContainsString('id="systemHealthIndicator"', $editorBody);
        self::assertStringNotContainsString('/admin/system/clear-cache', $editorBody);
        self::assertStringNotContainsString('backup-20261220-120000.zip', $editorBody);
        self::assertStringNotContainsString('Сбой архивации', $editorBody);
        self::assertStringNotContainsString('Проблемы прав на запись', $editorBody);
        self::assertStringNotContainsString('Динамика системных проверок', $editorBody);
        self::assertStringNotContainsString('Уведомления наблюдаемости', $editorBody);
    }

    public function testAdminDashboardShowsSystemDynamicsAndHealthNotificationsOnlyForAdmin(): void
    {
        $backupPath = $this->projectDir . '/storage/backups/backup-20261223-120000.zip';
        file_put_contents($backupPath, str_repeat('z', 1024));
        touch($backupPath, Carbon::now()->subDays(4)->getTimestamp());

        $failedAt = Carbon::now()->subHour();
        (new TaskStatusService($this->projectDir))->failure(
            TaskStatusService::TASK_BACKUP,
            'Сбой архивации',
            $failedAt,
            $failedAt,
        );

        $history = new SystemCheckHistoryService($this->projectDir);
        $firstAt = Carbon::now()->subDay();
        $secondAt = Carbon::now();
        self::assertTrue($history->append([
            'recorded_at' => $firstAt->toIso8601String(),
            'database_size_bytes' => 1024,
            'disk_free_bytes' => 5 * 1024 * 1024,
            'disk_used_percent' => 40,
            'backup_age_days' => 5,
            'cron_errors' => 1,
            'cron_error_tasks' => ['backup'],
            'permission_problems' => 1,
            'missing_required_extensions' => 0,
        ]));
        self::assertTrue($history->append([
            'recorded_at' => $secondAt->toIso8601String(),
            'database_size_bytes' => 2048,
            'disk_free_bytes' => 4 * 1024 * 1024,
            'disk_used_percent' => 45,
            'backup_age_days' => 4,
            'cron_errors' => 0,
            'cron_error_tasks' => [],
            'permission_problems' => 0,
            'missing_required_extensions' => 0,
        ]));

        $body = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin'))
            ->getBody();

        self::assertStringContainsString('id="system-dynamics"', $body);
        self::assertStringContainsString('Динамика системных проверок', $body);
        self::assertStringContainsString('Снимков: 2', $body);
        self::assertStringContainsString('data-dynamics-metric="database_size"', $body);
        self::assertStringContainsString('data-dynamics-metric="disk_free"', $body);
        self::assertStringContainsString('data-dynamics-metric="backup_age"', $body);
        self::assertStringContainsString('data-dynamics-metric="cron_errors"', $body);
        self::assertStringContainsString('2 КБ', $body);
        self::assertStringContainsString('+1 КБ', $body);
        self::assertStringContainsString('4 МБ', $body);
        self::assertStringContainsString('-1 МБ', $body);
        self::assertStringContainsString('4 дн.', $body);
        self::assertStringContainsString('-1 дн.', $body);
        self::assertStringContainsString('system-dynamics-bar', $body);
        self::assertStringContainsString('php bin/system-check.php', $body);

        self::assertStringContainsString('id="system-health"', $body);
        self::assertStringContainsString('Уведомления наблюдаемости', $body);
        self::assertStringContainsString('Пороги: бэкап 2 дн., диск 90%', $body);
        self::assertStringContainsString('data-health-key="cron-error-backup"', $body);
        self::assertStringContainsString('data-health-key="backup-stale"', $body);
        self::assertStringContainsString('Резервная копия устарела', $body);
        self::assertStringContainsString('Сбой архивации', $body);
        self::assertStringContainsString('id="systemHealthIndicator"', $body);
        self::assertStringContainsString('href="/admin#system-health"', $body);
        self::assertStringContainsString('data-health-level="critical"', $body);
        self::assertSame(1, preg_match('/id="systemHealthIndicator" data-health-count="(\d+)"/', $body, $matches));
        self::assertGreaterThan(0, (int) $matches[1]);

        $editorId = $this->createUser('Редактор', 'editor@example.com', UserRole::Editor);
        $_SESSION['auth_user_id'] = $editorId;
        $editorBody = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin'))
            ->getBody();

        self::assertStringNotContainsString('id="system-dynamics"', $editorBody);
        self::assertStringNotContainsString('id="system-health"', $editorBody);
        self::assertStringNotContainsString('id="systemHealthIndicator"', $editorBody);
        self::assertStringNotContainsString('Динамика системных проверок', $editorBody);
        self::assertStringNotContainsString('Уведомления наблюдаемости', $editorBody);
        self::assertStringNotContainsString('php bin/system-check.php', $editorBody);
    }

    public function testEditorDashboardHidesSystemMediaAdminPanelsAndActions(): void
    {
        $editorId = $this->createUser('Редактор', 'editor@example.com', UserRole::Editor);
        $_SESSION['auth_user_id'] = $editorId;

        NotFoundLog::query()->create([
            'path' => '/editor-missing',
            'hits' => 4,
            'last_seen_at' => Carbon::now(),
        ]);
        RedirectRule::query()->create([
            'source_path' => '/editor-old',
            'target_url' => '/editor-new',
            'status_code' => 301,
            'is_active' => true,
            'hits' => 1,
        ]);

        $body = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin'))
            ->getBody();

        self::assertStringContainsString('id="media-library"', $body);
        self::assertStringContainsString('href="/admin/media#upload"', $body);
        self::assertStringContainsString('href="/admin/tags/create"', $body);
        self::assertStringContainsString('href="/admin/categories/create"', $body);

        self::assertStringNotContainsString('href="/admin/audit"', $body);
        self::assertStringNotContainsString('href="/admin/system"', $body);
        self::assertStringNotContainsString('id="system-summary"', $body);
        self::assertStringNotContainsString('id="not-found-summary"', $body);
        self::assertStringNotContainsString('id="redirects-summary"', $body);
        self::assertStringNotContainsString('/editor-missing', $body);
        self::assertStringNotContainsString('/editor-old', $body);
        self::assertStringContainsString('action="/admin/media/summary/refresh"', $body);
        self::assertStringContainsString('Обновить сводку', $body);
    }

    private function section(string $body, string $startId, string $endId): string
    {
        $start = strpos($body, 'id="' . $startId . '"');
        $end = strpos($body, 'id="' . $endId . '"');

        self::assertNotFalse($start);
        self::assertNotFalse($end);

        return (string) substr($body, $start, $end - $start);
    }

    private function createUser(string $name, string $email, UserRole $role): int
    {
        $user = new User([
            'name' => $name,
            'email' => $email,
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
            'role' => $role,
        ]);
        $this->users->save($user);

        return (int) $user->id;
    }

    private function createAction(
        int $userId,
        string $userName,
        string $userEmail,
        string $action,
        string $label,
    ): void {
        AdminAction::query()->create([
            'user_id' => $userId,
            'user_name' => $userName,
            'user_email' => $userEmail,
            'action' => $action,
            'entity_type' => 'article',
            'entity_id' => null,
            'label' => $label,
            'ip_address' => '127.0.0.1',
        ]);
    }

    private function controller(?Flash $flash = null): DashboardController
    {
        return new DashboardController(
            new AuthService($this->session, $this->users, new LoginThrottle($this->throttleDir)),
            $flash ?? new Flash($this->session),
            $this->frontView(),
            new ArticleRepository(),
            new BookRepository(),
            new CategoryRepository(),
            new TagRepository(),
            new ViewService(new ViewRepository()),
            new AdminActionService(new AdminActionRepository()),
            new MediaLibrarySummaryService(
                $this->mediaManager(),
                new MediaReferenceService(new ArticleRepository(), new BookRepository()),
                $this->mediaTrash(),
            ),
            new SystemStatusService(
                $this->projectDir,
                new SystemStatusRepository(Capsule::connection()),
                new TaskStatusService($this->projectDir),
                'storage/backups',
            ),
            new NotFoundLogService(new NotFoundLogRepository()),
            new RedirectService(new RedirectRepository()),
            new AdminAttentionService(
                new ArticleRepository(),
                new BookRepository(),
                new CategoryRepository(),
                new TagRepository(),
            ),
            new SystemCheckHistoryService($this->projectDir),
            new SystemHealthService($this->settingsService()),
        );
    }

    private function settingsService(): SettingsService
    {
        return new SettingsService(
            new SettingsRepository(),
            new PageRepository(),
            [
                'observability' => [
                    'backup_max_age_days' => SettingsService::DEFAULT_BACKUP_MAX_AGE_DAYS,
                    'disk_used_percent' => SettingsService::DEFAULT_DISK_USED_PERCENT,
                ],
            ],
        );
    }

    private function mediaThumbnails(): MediaThumbnailService
    {
        return new MediaThumbnailService($this->projectDir);
    }

    private function mediaTrash(): MediaTrashService
    {
        return new MediaTrashService($this->projectDir, $this->mediaThumbnails());
    }

    private function mediaManager(): MediaManagerService
    {
        $thumbnails = $this->mediaThumbnails();

        return new MediaManagerService(
            $this->projectDir,
            new CoverImageService($this->projectDir, $thumbnails),
            $thumbnails,
            $this->mediaTrash(),
            new MediaMetadataService($this->projectDir),
            new ImageOptimizationService(),
        );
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

    private function placeImage(string $relativePath, int $width, int $height): void
    {
        $absolute = $this->projectDir . '/public/' . $relativePath;
        @mkdir(dirname($absolute), 0o775, true);
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 200));
        imagepng($image, $absolute);
        imagedestroy($image);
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
