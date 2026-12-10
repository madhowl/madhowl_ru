<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Csrf;
use League\Route\Http\Exception\ForbiddenException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CsrfMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Csrf $csrf,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (in_array($request->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $body = $request->getParsedBody();
            $token = is_array($body) ? ($body['_token'] ?? null) : null;

            if (!is_string($token) || $token === '') {
                $token = $request->getHeaderLine('X-CSRF-Token');
            }

            if (!$this->csrf->validate($token)) {
                throw new ForbiddenException('Неверный CSRF-токен.');
            }
        }

        return $handler->handle($request);
    }
}
