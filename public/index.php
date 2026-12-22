<?php

declare(strict_types=1);

use App\Core\Logger;
use App\Core\RequestContext;
use App\Core\SecurityHeaders;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequestFactory;
use Laminas\HttpHandlerRunner\Emitter\SapiEmitter;
use League\Route\Http\Exception\HttpExceptionInterface;
use Whoops\Handler\PrettyPageHandler;
use Whoops\Run;

/** @var \League\Route\Router $router */
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if (is_string($requestPath) && ($requestPath === '/install' || str_starts_with($requestPath, '/install/'))) {
    define('INSTALL_VIA_ROUTER', true);
    require __DIR__ . '/../install/install.php';
    exit;
}

$router = require __DIR__ . '/../src/bootstrap.php';

$debug = ($_ENV['APP_DEBUG'] ?? $_SERVER['APP_DEBUG'] ?? 'false') === 'true';

if ($debug) {
    $whoops = new Run();
    $whoops->pushHandler(new PrettyPageHandler());
    $whoops->register();
}

$request = ServerRequestFactory::fromGlobals();
$isMediaRequest = str_starts_with($request->getUri()->getPath(), '/admin/media/');

/** @var \League\Route\Strategy\ApplicationStrategy $strategy */
$strategy = $router->getStrategy();
$container = $strategy->getContainer();

try {
    $response = $router->dispatch($request);
} catch (HttpExceptionInterface $exception) {
    $status = $exception->getStatusCode();

    if ($status >= 500) {
        /** @var Logger $logger */
        $logger = $container->get(Logger::class);
        $logger->exception($exception, 'HTTP-ошибка ' . $status);
    }

    if ($isMediaRequest) {
        $response = new Response();
        $response->getBody()->write(json_encode([
            'error' => $exception->getMessage() !== '' ? $exception->getMessage() : 'Ошибка запроса.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $response = $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=UTF-8');
    } elseif ($status === 404) {
        $response = null;
        $method = strtoupper($request->getMethod());
        $requestPath = $request->getUri()->getPath();

        /** @var Logger $logger */
        $logger = $container->get(Logger::class);

        if ($method === 'GET' || $method === 'HEAD') {
            try {
                /** @var \App\Services\RedirectService $redirectService */
                $redirectService = $container->get(App\Services\RedirectService::class);
                $redirect = $redirectService->resolve($requestPath);

                if ($redirect !== null) {
                    $response = (new Response())
                        ->withStatus($redirect['status_code'])
                        ->withHeader('Location', $redirect['target_url']);
                }
            } catch (Throwable $redirectException) {
                $logger->exception($redirectException, 'Не удалось обработать редирект для 404');
            }

            if ($response === null) {
                /** @var \App\Services\NotFoundLogService $notFoundLogService */
                $notFoundLogService = $container->get(App\Services\NotFoundLogService::class);

                try {
                    $notFoundLogService->recordRequest($request);
                } catch (Throwable $logException) {
                    $logger->exception($logException, 'Не удалось записать ошибку 404 в журнал');
                }
            }
        }

        if ($response === null) {
            /** @var \App\Views\FrontView $frontView */
            $frontView = $container->get(App\Views\FrontView::class);

            $response = new Response();
            $response->getBody()->write($frontView->error404());
            $response = $response->withStatus(404);
        }
    } else {
        /** @var \App\Views\FrontView $frontView */
        $frontView = $container->get(App\Views\FrontView::class);

        $response = new Response();
        $response->getBody()->write(
            $frontView->errorPage($status, $exception->getMessage() !== '' ? $exception->getMessage() : 'Ошибка запроса.')
        );
        $response = $response->withStatus($status);
    }
} catch (Throwable $exception) {
    if ($debug) {
        throw $exception;
    }

    /** @var Logger $logger */
    $logger = $container->get(Logger::class);
    $logger->exception($exception, 'Необработанное исключение');

    if ($isMediaRequest) {
        $response = new Response();
        $response->getBody()->write(json_encode([
            'error' => 'Внутренняя ошибка сервера.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $response = $response
            ->withStatus(500)
            ->withHeader('Content-Type', 'application/json; charset=UTF-8');
    } else {
        /** @var \App\Views\FrontView $frontView */
        $frontView = $container->get(App\Views\FrontView::class);

        $response = new Response();
        $response->getBody()->write($frontView->errorPage(500, 'Внутренняя ошибка сервера.'));
        $response = $response->withStatus(500);
    }
}

$securityHeaders = $container->get(SecurityHeaders::class);
$hstsMaxAge = (int) ($_ENV['HSTS_MAX_AGE'] ?? $_SERVER['HSTS_MAX_AGE'] ?? 0);

foreach ($securityHeaders->headers(RequestContext::isHttps(), $hstsMaxAge) as $name => $value) {
    $response = $response->withHeader($name, $value);
}

(new SapiEmitter())->emit($response);
