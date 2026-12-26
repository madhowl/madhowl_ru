<?php

declare(strict_types=1);

use App\Controllers\Admin\ArticleController as AdminArticleController;
use App\Controllers\Admin\AuditController as AdminAuditController;
use App\Controllers\Admin\BookChapterController as AdminBookChapterController;
use App\Controllers\Admin\BookController as AdminBookController;
use App\Controllers\Admin\CategoryController as AdminCategoryController;
use App\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Controllers\Admin\GlobalSearchController as AdminGlobalSearchController;
use App\Controllers\Admin\MediaController as AdminMediaController;
use App\Controllers\Admin\PageController as AdminPageController;
use App\Controllers\Admin\ProfileController as AdminProfileController;
use App\Controllers\Admin\RedirectController as AdminRedirectController;
use App\Controllers\Admin\RevisionController as AdminRevisionController;
use App\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Controllers\Admin\SystemController as AdminSystemController;
use App\Controllers\Admin\TagController as AdminTagController;
use App\Controllers\Admin\UserController as AdminUserController;
use App\Controllers\AuthController;
use App\Controllers\BlogController;
use App\Controllers\BookController;
use App\Controllers\CategoryController;
use App\Controllers\HomeController;
use App\Controllers\PageController;
use App\Controllers\PostController;
use App\Controllers\RssController;
use App\Controllers\SearchController;
use App\Controllers\SitemapController;
use App\Controllers\TagController;
use App\Core\AdminNavigation;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Flash;
use App\Core\Logger;
use App\Core\LoginThrottle;
use App\Core\Pagination\PaginationPresenter;
use App\Core\SecurityHeaders;
use App\Core\Session;
use App\Http\Middleware\AdminOnlyMiddleware;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Repositories\AdminActionRepository;
use App\Repositories\AdminSearchRepository;
use App\Repositories\ArticleRepository;
use App\Repositories\BookChapterRepository;
use App\Repositories\BookRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\ContentRevisionRepository;
use App\Repositories\NotFoundLogRepository;
use App\Repositories\PageRepository;
use App\Repositories\RedirectRepository;
use App\Repositories\SearchRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\SystemStatusRepository;
use App\Repositories\TagRepository;
use App\Repositories\UserRepository;
use App\Repositories\ViewRepository;
use App\Security\PasswordPolicy;
use App\Security\RedirectValidator;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AdminSearchService;
use App\Services\AuthService;
use App\Services\BookCoverService;
use App\Services\BookService;
use App\Services\CategoryService;
use App\Services\ContentRevisionService;
use App\Services\ContentSanitizer;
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
use App\Services\SearchService;
use App\Services\SeoService;
use App\Services\SettingsService;
use App\Services\SystemCheckHistoryService;
use App\Services\SystemHealthService;
use App\Services\SystemStatusService;
use App\Services\TaskStatusService;
use App\Services\UserService;
use App\Services\ViewService;
use App\Views\FrontView;
use Dotenv\Dotenv;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use League\Container\Container;
use League\Route\RouteGroup;
use League\Route\Router;
use League\Route\Strategy\ApplicationStrategy;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

require __DIR__ . '/../vendor/autoload.php';

$basePath = dirname(__DIR__);

$dotenv = Dotenv::createImmutable($basePath);
$dotenv->load();

$siteConfig = require $basePath . '/config/site.php';
$taskStatusDirectory = getenv('TASK_STATUS_DIR');

if (!is_string($taskStatusDirectory) || trim($taskStatusDirectory) === '') {
    $taskStatusDirectory = $_ENV['TASK_STATUS_DIR'] ?? null;
}

if (!is_string($taskStatusDirectory) || trim($taskStatusDirectory) === '') {
    $taskStatusDirectory = $_SERVER['TASK_STATUS_DIR'] ?? null;
}

if (!is_string($taskStatusDirectory) || trim($taskStatusDirectory) === '') {
    $taskStatusDirectory = null;
}

$systemCheckHistoryDirectory = getenv('SYSTEM_CHECK_HISTORY_DIR');

if (!is_string($systemCheckHistoryDirectory) || trim($systemCheckHistoryDirectory) === '') {
    $systemCheckHistoryDirectory = $_ENV['SYSTEM_CHECK_HISTORY_DIR'] ?? null;
}

if (!is_string($systemCheckHistoryDirectory) || trim($systemCheckHistoryDirectory) === '') {
    $systemCheckHistoryDirectory = $_SERVER['SYSTEM_CHECK_HISTORY_DIR'] ?? null;
}

if (!is_string($systemCheckHistoryDirectory) || trim($systemCheckHistoryDirectory) === '') {
    $systemCheckHistoryDirectory = null;
}

$container = new Container();
$container->addShared(SecurityHeaders::class, new SecurityHeaders());

$capsule = Database::boot($basePath);

$container->addShared(Capsule::class, fn(): Capsule => $capsule);
$container->addShared(
    ConnectionInterface::class,
    fn(): ConnectionInterface => $capsule->getConnection()
);

$session = new Session();
if (PHP_SAPI !== 'cli') {
    $session->start();
}

$container->addShared(Session::class, $session);
$container->addShared(Csrf::class, new Csrf($session));
$container->addShared(Flash::class, new Flash($session));
$container->addShared(Logger::class, new Logger($basePath));

$container->add(AdminActionRepository::class);
$container->add(AdminSearchRepository::class);
$container->add(ArticleRepository::class);
$container->add(BookRepository::class);
$container->add(BookChapterRepository::class);
$container->add(CategoryRepository::class);
$container->add(NotFoundLogRepository::class);
$container->add(PageRepository::class);
$container->add(RedirectRepository::class);
$container->add(SettingsRepository::class);
$container->add(SystemStatusRepository::class)
    ->addArgument(ConnectionInterface::class);
$container->add(TagRepository::class);
$container->add(UserRepository::class);
$container->add(ViewRepository::class);
$container->add(PaginationPresenter::class);
$container->add(PasswordPolicy::class);
$container->add(RedirectValidator::class);

$container->addShared(AuthService::class)
    ->addArguments([
        Session::class,
        UserRepository::class,
        LoginThrottle::class,
    ]);

$container->add(LoginThrottle::class)
    ->addArgument($basePath . '/storage/cache/throttle');

$container->add(CategoryService::class)
    ->addArgument(CategoryRepository::class);

$container->add(ContentSanitizer::class);
$container->add(ContentRevisionRepository::class);

$container->add(ContentRevisionService::class)
    ->addArguments([
        ContentRevisionRepository::class,
        ArticleRepository::class,
        BookRepository::class,
        BookChapterRepository::class,
        PageRepository::class,
        ContentSanitizer::class,
        $basePath,
    ]);

$container->add(SettingsService::class)
    ->addArguments([
        SettingsRepository::class,
        PageRepository::class,
        $siteConfig,
    ]);

$container->add(SearchService::class);
$container->add(SearchRepository::class);

$container->add(RedirectService::class)
    ->addArgument(RedirectRepository::class);

$container->add(NotFoundLogService::class)
    ->addArguments([
        NotFoundLogRepository::class,
        Logger::class,
    ]);

$container->add(AdminActionService::class)
    ->addArguments([
        AdminActionRepository::class,
        Logger::class,
    ]);

$container->add(AdminAttentionService::class)
    ->addArguments([
        ArticleRepository::class,
        BookRepository::class,
        CategoryRepository::class,
        TagRepository::class,
    ]);

$container->add(AdminSearchService::class)
    ->addArguments([
        AdminSearchRepository::class,
        CategoryService::class,
    ]);

$container->add(TaskStatusService::class)
    ->addArguments([
        $basePath,
        $taskStatusDirectory,
    ]);

$container->add(SystemStatusService::class)
    ->addArguments([
        $basePath,
        SystemStatusRepository::class,
        TaskStatusService::class,
        null,
        Logger::class,
    ]);

$observabilityConfig = is_array($siteConfig['observability'] ?? null) ? $siteConfig['observability'] : [];

$container->add(SystemCheckHistoryService::class)
    ->addArguments([
        $basePath,
        $systemCheckHistoryDirectory,
        (int) ($observabilityConfig['history_retention_days'] ?? SystemCheckHistoryService::DEFAULT_RETENTION_DAYS),
        (int) ($observabilityConfig['history_max_records'] ?? SystemCheckHistoryService::DEFAULT_MAX_RECORDS),
    ]);

$container->add(SystemHealthService::class)
    ->addArgument(SettingsService::class);

$container->add(UserService::class)
    ->addArguments([
        UserRepository::class,
        ArticleRepository::class,
        BookRepository::class,
        PasswordPolicy::class,
    ]);

$container->add(ViewService::class)
    ->addArguments([
        ViewRepository::class,
        Logger::class,
    ]);

$container->add(SeoService::class)
    ->addArgument(SettingsService::class);

$container->add(BookService::class)
    ->addArguments([
        BookRepository::class,
        BookChapterRepository::class,
    ]);

$container->add(BookCoverService::class)
    ->addArguments([
        $basePath,
        MediaThumbnailService::class,
        ImageOptimizationService::class,
    ]);

$container->add(MediaThumbnailService::class)
    ->addArgument($basePath);

$container->add(ImageOptimizationService::class);

$container->add(CoverImageService::class)
    ->addArguments([
        $basePath,
        MediaThumbnailService::class,
        ImageOptimizationService::class,
    ]);

$container->add(MediaTrashService::class)
    ->addArguments([
        $basePath,
        MediaThumbnailService::class,
    ]);

$container->add(MediaMetadataService::class)
    ->addArgument($basePath);

$container->add(MediaManagerService::class)
    ->addArguments([
        $basePath,
        CoverImageService::class,
        MediaThumbnailService::class,
        MediaTrashService::class,
        MediaMetadataService::class,
        ImageOptimizationService::class,
    ]);

$container->add(MediaReferenceService::class)
    ->addArguments([
        ArticleRepository::class,
        BookRepository::class,
    ]);

$container->add(MediaLibrarySummaryService::class)
    ->addArguments([
        MediaManagerService::class,
        MediaReferenceService::class,
        MediaTrashService::class,
        $basePath . '/storage/cache',
        MediaLibrarySummaryService::CACHE_TTL_SECONDS,
    ]);

$container->addShared(CsrfMiddleware::class)
    ->addArgument(Csrf::class);

$container->addShared(AuthMiddleware::class)
    ->addArgument(AuthService::class);

$container->addShared(AdminOnlyMiddleware::class)
    ->addArgument(AuthService::class);

$container->addShared(Environment::class, function () use ($container, $basePath, $siteConfig): Environment {
    $templatesPath = $_ENV['TEMPLATES_PATH'] ?? 'templates';
    $absolutePath = str_starts_with($templatesPath, '/')
        ? $templatesPath
        : $basePath . '/' . $templatesPath;

    if (!is_dir($absolutePath)) {
        $absolutePath = $basePath . '/templates';
    }

    $debug = ($_ENV['APP_DEBUG'] ?? 'false') === 'true';
    $cachePath = $basePath . '/storage/cache/twig';

    if (!$debug && !is_dir($cachePath) && !mkdir($cachePath, 0o775, true) && !is_dir($cachePath)) {
        throw new RuntimeException('Не удалось создать каталог кэша Twig: ' . $cachePath);
    }

    $twig = new Environment(new FilesystemLoader($absolutePath), [
        'cache' => $debug ? false : $cachePath,
        'debug' => $debug,
        'strict_variables' => $debug,
        'auto_reload' => $debug,
    ]);

    /** @var AuthService $auth */
    $auth = $container->get(AuthService::class);
    /** @var Csrf $csrf */
    $csrf = $container->get(Csrf::class);

    $user = $auth->user();

    /** @var SettingsService $settings */
    $settings = $container->get(SettingsService::class);
    $site = $settings->site();

    $twig->addGlobal('site', $site);
    $twig->addGlobal('assets_base', $siteConfig['assets_base']);
    $twig->addGlobal('year', date('Y'));
    $twig->addGlobal('default_description', $site['description']);
    $twig->addGlobal('nav', $siteConfig['nav']);
    $twig->addGlobal('socials', $settings->socials());
    $twig->addGlobal('contacts', $settings->contacts());
    $twig->addGlobal('footer_pages', $settings->footerPages());
    $twig->addGlobal('footer_links', $siteConfig['footer_links']);
    $twig->addGlobal('admin_nav', AdminNavigation::filter($siteConfig['admin_nav'], $user));
    $twig->addGlobal('rss_url', $siteConfig['rss_path']);
    $twig->addGlobal('csrf_token', $csrf->token());
    $twig->addGlobal('csp_nonce', $container->get(SecurityHeaders::class)->nonce());
    $twig->addGlobal('flash', $container->get(Flash::class));
    $twig->addGlobal('current_user', $user === null ? null : [
        'name' => $user->name,
        'role' => $user->roleLabel(),
        'avatar' => 'assets/images/avatar-admin.png',
    ]);

    return $twig;
});

$container->add(FrontView::class)
    ->addArgument(Environment::class);

$container->add(HomeController::class)
    ->addArguments([
        ArticleRepository::class,
        CategoryService::class,
        TagRepository::class,
        FrontView::class,
        SeoService::class,
    ]);

$container->add(BlogController::class)
    ->addArguments([
        ArticleRepository::class,
        PaginationPresenter::class,
        CategoryService::class,
        TagRepository::class,
        FrontView::class,
        SeoService::class,
    ]);

$container->add(SearchController::class)
    ->addArguments([
        SearchRepository::class,
        PaginationPresenter::class,
        SearchService::class,
        CategoryService::class,
        TagRepository::class,
        FrontView::class,
        SeoService::class,
    ]);

$container->add(CategoryController::class)
    ->addArguments([
        CategoryRepository::class,
        ArticleRepository::class,
        PaginationPresenter::class,
        CategoryService::class,
        TagRepository::class,
        FrontView::class,
        SeoService::class,
    ]);

$container->add(PostController::class)
    ->addArguments([
        ArticleRepository::class,
        CategoryService::class,
        TagRepository::class,
        FrontView::class,
        SeoService::class,
        ViewService::class,
    ]);

$container->add(TagController::class)
    ->addArguments([
        ArticleRepository::class,
        PaginationPresenter::class,
        CategoryService::class,
        TagRepository::class,
        FrontView::class,
        SeoService::class,
    ]);

$container->add(PageController::class)
    ->addArguments([
        PageRepository::class,
        CategoryService::class,
        TagRepository::class,
        FrontView::class,
        SeoService::class,
    ]);

$container->add(SitemapController::class)
    ->addArguments([
        ArticleRepository::class,
        BookRepository::class,
        PageRepository::class,
        CategoryService::class,
        TagRepository::class,
        FrontView::class,
        SeoService::class,
    ]);

$container->add(AuthController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        RedirectValidator::class,
        AdminActionService::class,
    ]);

$container->add(RssController::class)
    ->addArguments([
        ArticleRepository::class,
        BookRepository::class,
        CategoryService::class,
        TagRepository::class,
        FrontView::class,
        SeoService::class,
        SettingsService::class,
    ]);

$container->add(AdminDashboardController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        ArticleRepository::class,
        BookRepository::class,
        CategoryRepository::class,
        TagRepository::class,
        ViewService::class,
        AdminActionService::class,
        MediaLibrarySummaryService::class,
        SystemStatusService::class,
        NotFoundLogService::class,
        RedirectService::class,
        AdminAttentionService::class,
        SystemCheckHistoryService::class,
        SystemHealthService::class,
    ]);

$container->add(AdminGlobalSearchController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        AdminSearchService::class,
        AdminAttentionService::class,
    ]);

$container->add(AdminSystemController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        SystemStatusService::class,
        AdminActionService::class,
        AdminAttentionService::class,
    ]);

$container->add(AdminArticleController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        ArticleRepository::class,
        CategoryService::class,
        TagRepository::class,
        UserRepository::class,
        CoverImageService::class,
        MediaManagerService::class,
        PaginationPresenter::class,
        ContentSanitizer::class,
        SeoService::class,
        RedirectValidator::class,
        ViewService::class,
        ContentRevisionService::class,
        AdminActionService::class,
        AdminAttentionService::class,
        MediaLibrarySummaryService::class,
    ]);

$container->add(BookController::class)
    ->addArguments([
        BookRepository::class,
        BookChapterRepository::class,
        PaginationPresenter::class,
        CategoryService::class,
        TagRepository::class,
        FrontView::class,
        SeoService::class,
        ViewService::class,
    ]);

$container->add(AdminBookController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        BookRepository::class,
        BookService::class,
        BookCoverService::class,
        MediaManagerService::class,
        MediaReferenceService::class,
        PaginationPresenter::class,
        ViewService::class,
        CategoryService::class,
        TagRepository::class,
        UserRepository::class,
        SeoService::class,
        RedirectValidator::class,
        ContentRevisionService::class,
        AdminActionService::class,
        AdminAttentionService::class,
        MediaLibrarySummaryService::class,
    ]);

$container->add(AdminBookChapterController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        BookRepository::class,
        BookChapterRepository::class,
        BookService::class,
        ContentSanitizer::class,
        ViewService::class,
        CategoryService::class,
        TagRepository::class,
        SeoService::class,
        ContentRevisionService::class,
        AdminActionService::class,
        AdminAttentionService::class,
        MediaLibrarySummaryService::class,
    ]);

$container->add(AdminMediaController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        MediaManagerService::class,
        MediaReferenceService::class,
        $siteConfig,
        AdminActionService::class,
        AdminAttentionService::class,
        MediaLibrarySummaryService::class,
    ]);

$container->add(AdminCategoryController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        CategoryService::class,
        AdminActionService::class,
        AdminAttentionService::class,
    ]);

$container->add(AdminTagController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        TagRepository::class,
        AdminActionService::class,
        AdminAttentionService::class,
    ]);

$container->add(AdminPageController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        PageRepository::class,
        ContentSanitizer::class,
        ContentRevisionService::class,
        AdminActionService::class,
        AdminAttentionService::class,
    ]);

$container->add(AdminRevisionController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        ContentRevisionService::class,
        AdminActionService::class,
        AdminAttentionService::class,
        MediaLibrarySummaryService::class,
    ]);

$container->add(AdminRedirectController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        RedirectService::class,
        NotFoundLogService::class,
        AdminActionService::class,
        AdminAttentionService::class,
    ]);

$container->add(AdminSettingsController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        SettingsService::class,
        AdminActionService::class,
        AdminAttentionService::class,
    ]);

$container->add(AdminProfileController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        UserService::class,
        AdminActionService::class,
        AdminAttentionService::class,
    ]);

$container->add(AdminUserController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        UserService::class,
        AdminActionService::class,
        AdminAttentionService::class,
    ]);

$container->add(AdminAuditController::class)
    ->addArguments([
        AuthService::class,
        Flash::class,
        FrontView::class,
        AdminActionService::class,
        PaginationPresenter::class,
        AdminAttentionService::class,
    ]);

$strategy = new ApplicationStrategy();
$strategy->setContainer($container);
$router = new Router();
$router->setStrategy($strategy);

$router->get('/', [HomeController::class, 'index']);
$router->get('/coming-soon', [HomeController::class, 'comingSoon']);
$router->get('/blog', [BlogController::class, 'index']);
$router->get('/books', [BookController::class, 'index']);
$router->get('/books/{bookSlug:[a-z0-9\-]+}/chapters/{chapterSlug:[a-z0-9\-]+}', [BookController::class, 'chapter']);
$router->get('/books/{slug:[a-z0-9\-]+}', [BookController::class, 'show']);
$router->get('/search', [SearchController::class, 'index']);
$router->get('/sitemap.xml', [SitemapController::class, 'sitemap']);
$router->get('/robots.txt', [SitemapController::class, 'robots']);
$router->get('/pages/{slug:[a-z0-9\-]+}', [PageController::class, 'show']);
$router->get('/post/{slug:[a-z0-9\-]+}', [PostController::class, 'show']);
$router->get('/tags/{slug:[a-z0-9\-]+}', [TagController::class, 'show']);
$router->get('/tag/{slug:[a-z0-9\-]+}', [TagController::class, 'legacyRedirect']);
$router->get('/categories/{path:[a-z0-9\-/]+}', [CategoryController::class, 'show']);
$router->get('/rss', [RssController::class, 'page']);
$router->get('/rss.xml', [RssController::class, 'show']);
$router->get('/dashboard', [HomeController::class, 'dashboardRedirect']);

$router->get('/login', [AuthController::class, 'showLogin']);
$router->post('/login', [AuthController::class, 'login']);

$router->group('/admin', static function (RouteGroup $group): void {
    $group->get('/', [AdminDashboardController::class, 'index']);
    $group->get('/search', [AdminGlobalSearchController::class, 'index']);
    $group->post('/logout', [AuthController::class, 'logout']);

    $group->get('/profile', [AdminProfileController::class, 'edit']);
    $group->post('/profile', [AdminProfileController::class, 'update']);


    $group->get('/articles', [AdminArticleController::class, 'index']);
    $group->get('/articles/create', [AdminArticleController::class, 'create']);
    $group->post('/articles', [AdminArticleController::class, 'store']);
    $group->post('/articles/bulk', [AdminArticleController::class, 'bulk']);
    $group->get('/articles/{id:\d+}/edit', [AdminArticleController::class, 'edit']);
    $group->get('/articles/{id:\d+}/preview', [AdminArticleController::class, 'preview']);
    $group->post('/articles/{id:\d+}', [AdminArticleController::class, 'update']);
    $group->post('/articles/{id:\d+}/publish', [AdminArticleController::class, 'publish']);
    $group->post('/articles/{id:\d+}/unpublish', [AdminArticleController::class, 'unpublish']);
    $group->post('/articles/{id:\d+}/delete', [AdminArticleController::class, 'destroy']);
    $group->post('/articles/{id:\d+}/restore', [AdminArticleController::class, 'restore']);
    $group->post('/articles/{id:\d+}/force-delete', [AdminArticleController::class, 'forceDelete']);

    $group->get('/books', [AdminBookController::class, 'index']);
    $group->get('/books/create', [AdminBookController::class, 'create']);
    $group->post('/books', [AdminBookController::class, 'store']);
    $group->post('/books/bulk', [AdminBookController::class, 'bulk']);
    $group->get('/books/{id:\d+}/edit', [AdminBookController::class, 'edit']);
    $group->get('/books/{id:\d+}/preview', [AdminBookController::class, 'preview']);
    $group->post('/books/{id:\d+}', [AdminBookController::class, 'update']);
    $group->post('/books/{id:\d+}/publish', [AdminBookController::class, 'publish']);
    $group->post('/books/{id:\d+}/unpublish', [AdminBookController::class, 'unpublish']);
    $group->post('/books/{id:\d+}/delete', [AdminBookController::class, 'destroy']);
    $group->post('/books/{id:\d+}/restore', [AdminBookController::class, 'restore']);
    $group->post('/books/{id:\d+}/force-delete', [AdminBookController::class, 'forceDelete']);
    $group->get('/books/{bookId:\d+}/chapters', [AdminBookChapterController::class, 'index']);
    $group->get('/books/{bookId:\d+}/chapters/create', [AdminBookChapterController::class, 'create']);
    $group->post('/books/{bookId:\d+}/chapters', [AdminBookChapterController::class, 'store']);
    $group->get('/books/{bookId:\d+}/chapters/{id:\d+}/edit', [AdminBookChapterController::class, 'edit']);
    $group->get('/books/{bookId:\d+}/chapters/{id:\d+}/preview', [AdminBookChapterController::class, 'preview']);
    $group->post('/books/{bookId:\d+}/chapters/{id:\d+}', [AdminBookChapterController::class, 'update']);
    $group->post('/books/{bookId:\d+}/chapters/{id:\d+}/delete', [AdminBookChapterController::class, 'destroy']);
    $group->post('/books/{bookId:\d+}/chapters/{id:\d+}/restore', [AdminBookChapterController::class, 'restore']);
    $group->post('/books/{bookId:\d+}/chapters/{id:\d+}/force-delete', [AdminBookChapterController::class, 'forceDelete']);

    $group->get('/revisions/{type:[a-z]+}/{id:\d+}', [AdminRevisionController::class, 'index']);
    $group->get('/revisions/{type:[a-z]+}/{id:\d+}/{revisionId:\d+}', [AdminRevisionController::class, 'show']);
    $group->post('/revisions/{type:[a-z]+}/{id:\d+}/{revisionId:\d+}/restore', [AdminRevisionController::class, 'restore']);


    $group->get('/media', [AdminMediaController::class, 'index']);
    $group->get('/media/items', [AdminMediaController::class, 'items']);
    $group->get('/media/folders', [AdminMediaController::class, 'folders']);
    $group->get('/media/trash', [AdminMediaController::class, 'trash']);
    $group->get('/media/trash/thumbnail', [AdminMediaController::class, 'trashThumbnail']);
    $group->post('/media/summary/refresh', [AdminMediaController::class, 'refreshSummary']);
    $group->post('/media/upload', [AdminMediaController::class, 'upload']);
    $group->post('/media/metadata', [AdminMediaController::class, 'updateMetadata']);
    $group->post('/media/delete', [AdminMediaController::class, 'deleteFile']);
    $group->post('/media/bulk/delete', [AdminMediaController::class, 'bulkDelete']);
    $group->post('/media/bulk/move', [AdminMediaController::class, 'bulkMove']);
    $group->post('/media/trash/restore', [AdminMediaController::class, 'restoreTrash']);
    $group->post('/media/trash/delete', [AdminMediaController::class, 'deleteTrash']);
    $group->post('/media/trash/empty', [AdminMediaController::class, 'emptyTrash']);
    $group->post('/media/rename', [AdminMediaController::class, 'renameFile']);
    $group->post('/media/move', [AdminMediaController::class, 'moveFile']);
    $group->post('/media/folders', [AdminMediaController::class, 'createFolder']);
    $group->post('/media/folders/delete', [AdminMediaController::class, 'deleteFolder']);
    $group->post('/media/folders/rename', [AdminMediaController::class, 'renameFolder']);
    $group->post('/media/folders/move', [AdminMediaController::class, 'moveFolder']);

    $group->get('/categories', [AdminCategoryController::class, 'index']);
    $group->get('/categories/create', [AdminCategoryController::class, 'create']);
    $group->post('/categories', [AdminCategoryController::class, 'store']);
    $group->get('/categories/{id:\d+}/edit', [AdminCategoryController::class, 'edit']);
    $group->post('/categories/{id:\d+}', [AdminCategoryController::class, 'update']);
    $group->post('/categories/{id:\d+}/delete', [AdminCategoryController::class, 'destroy']);

    $group->get('/tags', [AdminTagController::class, 'index']);
    $group->get('/tags/create', [AdminTagController::class, 'create']);
    $group->post('/tags', [AdminTagController::class, 'store']);
    $group->get('/tags/{id:\d+}/edit', [AdminTagController::class, 'edit']);
    $group->post('/tags/{id:\d+}', [AdminTagController::class, 'update']);
    $group->post('/tags/{id:\d+}/delete', [AdminTagController::class, 'destroy']);

    $group->get('/pages', [AdminPageController::class, 'index']);
    $group->get('/pages/create', [AdminPageController::class, 'create']);
    $group->post('/pages', [AdminPageController::class, 'store']);
    $group->get('/pages/{id:\d+}/edit', [AdminPageController::class, 'edit']);
    $group->post('/pages/{id:\d+}', [AdminPageController::class, 'update']);
    $group->post('/pages/{id:\d+}/delete', [AdminPageController::class, 'destroy']);
    $group->post('/pages/{id:\d+}/restore', [AdminPageController::class, 'restore']);
    $group->post('/pages/{id:\d+}/force-delete', [AdminPageController::class, 'forceDelete']);

})->middleware($container->get(AuthMiddleware::class));

$router->group('/admin', static function (RouteGroup $group): void {
    $group->get('/system', [AdminSystemController::class, 'index']);
    $group->post('/system/clear-cache', [AdminSystemController::class, 'clearTwigCache']);

    $group->get('/users', [AdminUserController::class, 'index']);
    $group->get('/users/create', [AdminUserController::class, 'create']);
    $group->post('/users', [AdminUserController::class, 'store']);
    $group->get('/users/{id:\d+}/edit', [AdminUserController::class, 'edit']);
    $group->post('/users/{id:\d+}', [AdminUserController::class, 'update']);
    $group->post('/users/{id:\d+}/delete', [AdminUserController::class, 'destroy']);

    $group->get('/redirects', [AdminRedirectController::class, 'index']);
    $group->get('/redirects/create', [AdminRedirectController::class, 'create']);
    $group->post('/redirects', [AdminRedirectController::class, 'store']);
    $group->post('/redirects/not-found/clear', [AdminRedirectController::class, 'clearNotFound']);
    $group->post('/redirects/not-found/{id:\d+}/delete', [AdminRedirectController::class, 'destroyNotFound']);
    $group->get('/redirects/{id:\d+}/edit', [AdminRedirectController::class, 'edit']);
    $group->post('/redirects/{id:\d+}', [AdminRedirectController::class, 'update']);
    $group->post('/redirects/{id:\d+}/delete', [AdminRedirectController::class, 'destroy']);

    $group->get('/settings', [AdminSettingsController::class, 'edit']);
    $group->post('/settings', [AdminSettingsController::class, 'update']);

    $group->get('/audit/export', [AdminAuditController::class, 'export']);
    $group->get('/audit', [AdminAuditController::class, 'index']);
})->middleware($container->get(AuthMiddleware::class))->middleware($container->get(AdminOnlyMiddleware::class));

$router->middleware($container->get(CsrfMiddleware::class));

return $router;
