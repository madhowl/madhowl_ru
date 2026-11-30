<?php
declare(strict_types=1);

use App\Mappers\ArticleMapper;
use App\Models\ArticleStatus;
use App\Views\FrontView;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

require __DIR__ . '/../vendor/autoload.php';
$basePath = dirname(__DIR__); // корень проекта

$dotenv = Dotenv\Dotenv::createImmutable($basePath);
$dotenv->load();


$container = new League\Container\Container();

// Twig Environment
$container->add(Environment::class, function () {
    $loader = new FilesystemLoader($_ENV['TEMPLATES_PATH']);
    return new Environment($loader);
});

$container->add(FrontView::class)
    ->addArguments([Environment::class]);

// Регистрируем PDO через замыкание
$container->addShared(PDO::class, function () use ($basePath): PDO {
    $driver = $_ENV['DB_CONNECTION'] ?? 'mysql';
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    if ($driver === 'sqlite') {
        $dbPath = $_ENV['DB_DATABASE'] ?? '/storage/database.sqlite';
        // Превращаем относительный путь в абсолютный от корня проекта
        if ($dbPath !== ':memory:' && !str_starts_with($dbPath, '/') && !preg_match('/^[a-zA-Z]:\\\\/', $dbPath)) {
            $dbPath = rtrim($basePath, '/') . '/' . ltrim($dbPath, '/');
        }
        $pdo = new PDO('sqlite:'.$basePath . $dbPath, null, null, $options);
        // Обязательные оптимизации и защита целостности для SQLite
        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA synchronous = NORMAL;');
        $pdo->exec('PRAGMA busy_timeout = 5000;');
        return $pdo;
    }

    if ($driver === 'mysql') {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $_ENV['DB_HOST'] ?? '127.0.0.1',
            $_ENV['DB_PORT'] ?? '3306',
            $_ENV['DB_DATABASE'] ?? ''
        );
        return new PDO(
            $dsn,
            $_ENV['DB_USERNAME'] ?? 'root',
            $_ENV['DB_PASSWORD'] ?? '',
            $options
        );
    }
    throw new InvalidArgumentException("Unsupported DB driver: {$driver}");
});

$container->add(ArticleMapper::class)
    ->addArguments([PDO::class]);
$ar =  $container->get(ArticleMapper::class);
dd($ar->findPublishedBySlug('generatory-i-operator-yield-5'));


$container->add(FrontController::class)
    ->addArgument($container->get(PostRepositoryInterface::class))
    ->addArgument($container->get(FrontView::class));

$strategy = (new ApplicationStrategy)->setContainer($container);
$router = (new Router)->setStrategy($strategy);

//$router->middleware(new AuthMiddleware);

return $router;
