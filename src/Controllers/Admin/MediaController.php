<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Services\AuthService;
use App\Services\MediaManagerService;
use App\Views\FrontView;
use DomainException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class MediaController extends AbstractAdminController
{
    /**
     * @param array<string, mixed> $siteConfig
     */
    public function __construct(
        AuthService $authService,
        Flash $flash,
        FrontView $frontView,
        private readonly MediaManagerService $mediaManagerService,
        private readonly array $siteConfig,
    ) {
        parent::__construct($authService, $flash, $frontView);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $scope = is_string($query['scope'] ?? null) ? $query['scope'] : 'editor';

        try {
            $items = array_map(
                fn(array $item): array => $this->present($item),
                $this->mediaManagerService->list($scope)
            );
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        return $this->json([
            'scope' => $scope,
            'items' => $items,
        ]);
    }

    public function upload(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $scope = is_string($body['scope'] ?? null) ? $body['scope'] : 'editor';

        try {
            $item = $this->mediaManagerService->upload($scope, $this->uploadedFile($request, 'file'));
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        return $this->json(['item' => $this->present($item)], 201);
    }

    /**
     * @param array{name: string, path: string, size: int, width: int, height: int, modified_at: string} $item
     * @return array{name: string, path: string, size: int, width: int, height: int, modified_at: string, url: string}
     */
    private function present(array $item): array
    {
        $item['url'] = $this->url($item['path']);

        return $item;
    }

    private function url(string $path): string
    {
        $base = rtrim((string) ($this->siteConfig['assets_base'] ?? ''), '/');

        return $base . '/' . ltrim($path, '/');
    }
}
