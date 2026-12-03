<?php

declare(strict_types=1);

use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequestFactory;
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;
use League\Route\Http\Exception\HttpExceptionInterface;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Run;

/** @var \League\Route\Router $router */
$router = require __DIR__ . '/../src/bootstrap.php';

$debug = ($_ENV['APP_DEBUG'] ?? $_SERVER['APP_DEBUG'] ?? 'false') === 'true';

if ($debug) {
    $whoops = new Run();
    $whoops->pushHandler(new PrettyPageHandler());
    $whoops->register();
}

$request = ServerRequestFactory::fromGlobals();

/** @var \League\Route\Strategy\ApplicationStrategy $strategy */
$strategy = $router->getStrategy();
$container = $strategy->getContainer();

try {
    $response = $router->dispatch($request);
} catch (HttpExceptionInterface $exception) {
    $status = $exception->getStatusCode();
    /** @var \App\Views\FrontView $frontView */
    $frontView = $container->get(App\Views\FrontView::class);

    $response = new Response();
    $response->getBody()->write(
        $status === 404
            ? $frontView->error404()
            : $frontView->errorPage($status, $exception->getMessage() !== '' ? $exception->getMessage() : 'Ошибка запроса.')
    );
    $response = $response->withStatus($status);
} catch (Throwable $exception) {
    if ($debug) {
        throw $exception;
    }

    error_log((string) $exception);

    /** @var \App\Views\FrontView $frontView */
    $frontView = $container->get(App\Views\FrontView::class);

    $response = new Response();
    $response->getBody()->write($frontView->errorPage(500, 'Внутренняя ошибка сервера.'));
    $response = $response->withStatus(500);
}

$response = $response
    ->withHeader('X-Content-Type-Options', 'nosniff')
    ->withHeader('X-Frame-Options', 'SAMEORIGIN')
    ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

(new SapiEmitter())->emit($response);
