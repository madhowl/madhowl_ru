<?php

declare(strict_types=1);

use App\Controllers\BlogController;
use App\Controllers\CategoryController;
use App\Controllers\HomeController;
use App\Controllers\PostController;
use App\Controllers\TagController;
use App\Core\Database;
use App\Core\Pagination\PaginationPresenter;
use App\Repositories\ArticleRepository;
use App\Repositories\CategoryRepository;
use App\Repositories\TagRepository;
use App\Repositories\UserRepository;
use App\Services\CategoryService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use League\Container\Container;
use League\Route\Router;
use League\Route\Strategy\ApplicationStrategy;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

require __DIR__ . '/../vendor/autoload.php';

$basePath = dirname(__DIR__);

$dotenv = Dotenv\Dotenv::createImmutable($basePath);
$dotenv->load();

$container = new Container();

$container->add(Environment::class, function () use ($basePath): Environment {
    $templatesPath = $_ENV['TEMPLATES_PATH'] ?? 'templates';
    $absolutePath = str_starts_with($templatesPath, '/')
        ? $templatesPath
        : $basePath . '/' . $templatesPath;

    if (!is_dir($absolutePath)) {
        $absolutePath = $basePath . '/templates';
    }

    return new Environment(new FilesystemLoader($absolutePath));
});

$container->add(FrontView::class)
    ->addArgument(Environment::class);

$capsule = Database::boot($basePath);

$container->addShared(Capsule::class, fn (): Capsule => $capsule);
$container->addShared(
    ConnectionInterface::class,
    fn (): ConnectionInterface => $capsule->getConnection()
);

$container->add(ArticleRepository::class);
$container->add(CategoryRepository::class);
$container->add(TagRepository::class);
$container->add(UserRepository::class);
$container->add(PaginationPresenter::class);

$container->add(CategoryService::class)
    ->addArgument(CategoryRepository::class);

$container->add(HomeController::class)
    ->addArgument(FrontView::class);

$container->add(BlogController::class)
    ->addArguments([
        ArticleRepository::class,
        CategoryService::class,
        TagRepository::class,
        PaginationPresenter::class,
        FrontView::class,
    ]);

$container->add(CategoryController::class)
    ->addArguments([
        CategoryRepository::class,
        CategoryService::class,
        ArticleRepository::class,
        TagRepository::class,
        PaginationPresenter::class,
        FrontView::class,
    ]);

$container->add(PostController::class)
    ->addArguments([
        ArticleRepository::class,
        CategoryRepository::class,
        CategoryService::class,
        TagRepository::class,
        FrontView::class,
    ]);

$container->add(TagController::class)
    ->addArguments([
        TagRepository::class,
        ArticleRepository::class,
        CategoryService::class,
        PaginationPresenter::class,
        FrontView::class,
    ]);

$strategy = (new ApplicationStrategy())->setContainer($container);
$router = (new Router())->setStrategy($strategy);

$router->get('/', [HomeController::class, 'comingSoon']);
$router->get('/coming-soon', [HomeController::class, 'comingSoon']);
$router->get('/blog', [BlogController::class, 'index']);
$router->get('/post/{slug:[a-z0-9\-]+}', [PostController::class, 'show']);
$router->get('/tag/{slug:[a-z0-9\-]+}', [TagController::class, 'show']);
$router->get('/categories/{path:[a-z0-9\-/]+}', [CategoryController::class, 'show']);

return $router;
