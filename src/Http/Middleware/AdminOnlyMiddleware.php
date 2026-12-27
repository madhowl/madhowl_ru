<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\AuthService;
use League\Route\Http\Exception\ForbiddenException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class AdminOnlyMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly AuthService $authService,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->authService->user()?->isAdmin()) {
            throw new ForbiddenException('Недостаточно прав для доступа к разделу.');
        }

        return $handler->handle($request);
    }
}
