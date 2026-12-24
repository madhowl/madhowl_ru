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
use App\Models\Tag;
use App\Models\User;
use App\Models\UserRole;
use App\Models\ViewTarget;
use App\Repositories\AdminActionRepository;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\TagRepository;
use App\Repositories\UserRepository;
use App\Repositories\ViewRepository;
use App\Services\AdminActionService;
use App\Services\AuthService;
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

        Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Просроченная статья',
            'slug' => 'overdue-article',
            'content' => '<p>Черновик</p>',
            'status' => ArticleStatus::Draft,
            'published_at' => Carbon::now()->subDay(),
        ]);

        Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Неполная статья',
            'slug' => 'incomplete-article',
            'content' => '<p>Текст</p>',
            'status' => ArticleStatus::Published,
            'published_at' => Carbon::now()->subDay(),
        ]);

        Book::query()->create([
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
        self::assertStringNotContainsString('Всё в порядке: срочных задач нет.', $body);

        $editorId = $this->createUser('Редактор', 'editor@example.com', UserRole::Editor);
        $_SESSION['auth_user_id'] = $editorId;

        $editorBody = (string) $this->controller()
            ->index(new ServerRequest(method: 'GET', uri: '/admin'))
            ->getBody();

        self::assertStringContainsString('Всё в порядке: срочных задач нет.', $editorBody);
        self::assertStringNotContainsString('Пустые категории', $editorBody);
        self::assertStringNotContainsString('Пустые теги', $editorBody);
        self::assertStringNotContainsString('Залежавшийся черновик', $editorBody);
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
}
