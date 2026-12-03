<?php

declare(strict_types=1);

namespace App\Controllers;

use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

abstract class AbstractController
{
    protected function responseWrapper(string $html, int $status = 200): ResponseInterface
    {
        $response = new Response();
        $response->getBody()->write($html);

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'text/html; charset=UTF-8');
    }

    protected function redirect(string $url, int $status = 302): ResponseInterface
    {
        $response = new Response();
        $response->getBody()->write('');

        return $response
            ->withStatus($status)
            ->withHeader('Location', $url);
    }

    protected function currentPage(ServerRequestInterface $request): int
    {
        $query = $request->getQueryParams();

        return max(1, (int) ($query['page'] ?? 1));
    }

    /**
     * @return array<string, mixed>
     */
    protected function queryWithoutPage(ServerRequestInterface $request): array
    {
        return array_diff_key($request->getQueryParams(), ['page' => true]);
    }
}
