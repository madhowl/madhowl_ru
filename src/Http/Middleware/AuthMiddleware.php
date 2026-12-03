<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\AuthService;
use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly AuthService $authService,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->authService->check()) {
            return $handler->handle($request);
        }

        $redirect = $request->getUri()->getPath();
        $query = $request->getUri()->getQuery();

        if ($query !== '') {
            $redirect .= '?' . $query;
        }

        $response = new Response();
        $response->getBody()->write('');

        return $response
            ->withStatus(302)
            ->withHeader('Location', '/login?redirect=' . rawurlencode($redirect));
    }
}
