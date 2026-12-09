<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Csrf;
use App\Core\Session;
use App\Http\Middleware\CsrfMiddleware;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use League\Route\Http\Exception\ForbiddenException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CsrfMiddlewareTest extends TestCase
{
    private Csrf $csrf;
    private CsrfMiddleware $middleware;

    protected function setUp(): void
    {
        $_SESSION = [];

        $this->csrf = new Csrf(new Session());
        $this->middleware = new CsrfMiddleware($this->csrf);
    }

    public function testPostWithFormTokenPasses(): void
    {
        $request = new ServerRequest(
            method: 'POST',
            parsedBody: ['_token' => $this->csrf->token()],
        );

        $response = $this->middleware->process($request, $this->handler());

        self::assertSame(204, $response->getStatusCode());
    }

    public function testPostWithHeaderTokenPasses(): void
    {
        $request = (new ServerRequest([], [], null, 'POST'))
            ->withHeader('X-CSRF-Token', $this->csrf->token());

        $response = $this->middleware->process($request, $this->handler());

        self::assertSame(204, $response->getStatusCode());
    }

    public function testPostWithoutTokenIsRejected(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->middleware->process(new ServerRequest([], [], null, 'POST'), $this->handler());
    }

    public function testPostWithInvalidTokenIsRejected(): void
    {
        $request = (new ServerRequest([], [], null, 'POST'))
            ->withHeader('X-CSRF-Token', 'invalid-token');

        $this->expectException(ForbiddenException::class);

        $this->middleware->process($request, $this->handler());
    }

    public function testSafeMethodSkipsValidation(): void
    {
        $request = new ServerRequest([], [], null, 'GET');

        $response = $this->middleware->process($request, $this->handler());

        self::assertSame(204, $response->getStatusCode());
    }

    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(status: 204);
            }
        };
    }
}
