<?php

declare(strict_types=1);

namespace App\Controllers;

use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

abstract class AbstractController
{
    /**
     * @param array<string, mixed> $data
     */
    protected function json(array $data, int $status = 200): ResponseInterface
    {
        $response = new Response();
        $response->getBody()->write(
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=UTF-8');
    }

    /**
     * @return array<string, mixed>
     */
    protected function body(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();

        return is_array($body) ? $body : [];
    }

    protected function uploadedFile(ServerRequestInterface $request, string $field): ?UploadedFileInterface
    {
        $files = $request->getUploadedFiles();
        $file = $files[$field] ?? null;

        return $file instanceof UploadedFileInterface ? $file : null;
    }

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
