<?php

declare(strict_types=1);

use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequestFactory;
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;
use League\Route\Http\Exception\NotFoundException;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Run;

/** @var \League\Route\Router $router */
$router = require __DIR__ . '/../src/bootstrap.php';

if (($_ENV['APP_DEBUG'] ?? 'false') === 'true') {
    $whoops = new Run();
    $whoops->pushHandler(new PrettyPageHandler());
    $whoops->register();
}

$request = ServerRequestFactory::fromGlobals();

try {
    $response = $router->dispatch($request);
} catch (NotFoundException) {
    /** @var \League\Route\Strategy\ApplicationStrategy $strategy */
    $strategy = $router->getStrategy();
    /** @var \App\Views\FrontView $frontView */
    $frontView = $strategy->getContainer()->get(App\Views\FrontView::class);

    $response = new Response();
    $response->getBody()->write($frontView->error404());
    $response = $response->withStatus(404);
}

(new SapiEmitter())->emit($response);
