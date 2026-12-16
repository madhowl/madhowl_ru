<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Services\AuthService;
use App\Services\MediaManagerService;
use App\Services\MediaReferenceService;
use App\Views\FrontView;
use DomainException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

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
        private readonly MediaReferenceService $mediaReferenceService,
        private readonly array $siteConfig,
    ) {
        parent::__construct($authService, $flash, $frontView);
    }

    public function index(): ResponseInterface
    {
        return $this->adminView('pages/admin/media/index.html.twig', [
            'active_nav' => 'media',
            'page_title' => 'Медиатека',
            'page_subtitle' => 'Обложки статей и изображения из контента',
        ]);
    }

    public function items(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $scope = is_string($query['scope'] ?? null) ? $query['scope'] : 'editor';
        $path = is_string($query['path'] ?? null) ? $query['path'] : '';
        $search = is_string($query['q'] ?? null) ? trim($query['q']) : '';
        $sort = is_string($query['sort'] ?? null) ? $query['sort'] : 'date';
        $direction = is_string($query['dir'] ?? null) ? $query['dir'] : 'desc';
        $page = is_numeric($query['page'] ?? null) ? max(1, (int) $query['page']) : 1;
        $perPage = is_numeric($query['per_page'] ?? null) ? min(100, max(1, (int) $query['per_page'])) : 40;
        $unusedOnly = ($query['unused'] ?? null) === '1';

        try {
            $items = $this->mediaManagerService->list($scope, $path, $search, $sort, $direction);
            $folders = $this->mediaManagerService->folders($scope, $path);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        if ($search !== '') {
            $folders = array_values(array_filter(
                $folders,
                static fn(array $folder): bool => stripos($folder['name'], $search) !== false
            ));
        }

        $usage = null;

        if ($unusedOnly) {
            $usage = $this->mediaReferenceService->usageMap($scope, array_column($items, 'path'));
            $items = array_values(array_filter(
                $items,
                static fn(array $item): bool => ($usage[$item['path']] ?? 0) === 0
            ));
        }

        $total = count($items);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);

        if ($usage === null) {
            $usage = $this->mediaReferenceService->usageMap($scope, array_column($slice, 'path'));
        }

        $presented = array_map(
            fn(array $item): array => $this->present($item, $scope, $usage[$item['path']] ?? 0),
            $slice
        );

        return $this->json([
            'scope' => $scope,
            'path' => $path,
            'folders' => $folders,
            'items' => $presented,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'has_more' => $page * $perPage < $total,
        ]);
    }

    public function folders(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $scope = is_string($query['scope'] ?? null) ? $query['scope'] : 'editor';

        try {
            $folders = $this->mediaManagerService->folderTree($scope);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        return $this->json([
            'scope' => $scope,
            'folders' => $folders,
        ]);
    }

    public function upload(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $scope = $this->scope($body);
        $path = $this->stringValue($body, 'path');

        try {
            $item = $this->mediaManagerService->upload($scope, $this->uploadedFile($request, 'file'), $path);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        return $this->json(['item' => $this->present($item, $scope)], 201);
    }

    public function deleteFile(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $scope = $this->scope($body);
        $path = $this->stringValue($body, 'path');

        try {
            $usages = $this->mediaReferenceService->countUsages($scope, $path);

            if ($usages > 0) {
                return $this->json(['error' => $this->usageMessage($usages)], 422);
            }

            $this->mediaManagerService->deleteFile($scope, $path);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        return $this->json(['deleted' => true]);
    }

    public function createFolder(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $scope = $this->scope($body);
        $path = $this->stringValue($body, 'path');
        $name = $this->stringValue($body, 'name');

        try {
            $folder = $this->mediaManagerService->createFolder($scope, $path, $name);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        return $this->json(['folder' => $folder], 201);
    }

    public function deleteFolder(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $scope = $this->scope($body);
        $path = $this->stringValue($body, 'path');

        try {
            $this->mediaManagerService->deleteFolder($scope, $path);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        return $this->json(['deleted' => true]);
    }

    public function renameFolder(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $scope = $this->scope($body);
        $path = $this->stringValue($body, 'path');
        $name = $this->stringValue($body, 'name');

        try {
            $result = $this->mediaManagerService->renameFolder($scope, $path, $name);
            $affected = $this->rewriteReferences($scope, $result);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        return $this->json([
            'folder' => $result['folder'],
            'affected_articles' => $affected,
        ]);
    }

    public function moveFolder(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $scope = $this->scope($body);
        $path = $this->stringValue($body, 'path');
        $target = $this->stringValue($body, 'target');

        try {
            $result = $this->mediaManagerService->moveFolder($scope, $path, $target);
            $affected = $this->rewriteReferences($scope, $result);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        return $this->json([
            'folder' => $result['folder'],
            'affected_articles' => $affected,
        ]);
    }

    public function renameFile(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $scope = $this->scope($body);
        $path = $this->stringValue($body, 'path');
        $name = $this->stringValue($body, 'name');

        try {
            $result = $this->mediaManagerService->renameFile($scope, $path, $name);
            $affected = $this->rewriteFileReferences($scope, $result);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        $usage = $this->mediaReferenceService->usageMap($scope, [$result['new_path']]);

        return $this->json([
            'item' => $this->present($result['item'], $scope, $usage[$result['new_path']] ?? 0),
            'affected_articles' => $affected,
        ]);
    }

    public function moveFile(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $scope = $this->scope($body);
        $path = $this->stringValue($body, 'path');
        $target = $this->stringValue($body, 'target');

        try {
            $result = $this->mediaManagerService->moveFile($scope, $path, $target);
            $affected = $this->rewriteFileReferences($scope, $result);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        $usage = $this->mediaReferenceService->usageMap($scope, [$result['new_path']]);

        return $this->json([
            'item' => $this->present($result['item'], $scope, $usage[$result['new_path']] ?? 0),
            'affected_articles' => $affected,
        ]);
    }

    /**
     * @param array{old_path: string, new_path: string, item: array{name: string, path: string, size: int, width: int, height: int, modified_at: string}} $result
     *
     * @throws Throwable
     */
    private function rewriteFileReferences(string $scope, array $result): int
    {
        try {
            return $this->mediaReferenceService->rewriteFileReferences(
                $scope,
                $result['old_path'],
                $result['new_path']
            );
        } catch (Throwable $exception) {
            try {
                $this->mediaManagerService->restoreFilePath(
                    $scope,
                    $result['new_path'],
                    $result['old_path']
                );
            } catch (DomainException) {
                // Если откат не удался, возвращаем исходную ошибку обновления ссылок.
            }

            throw $exception;
        }
    }

    /**
     * @param array{
     *     folder: array{name: string, path: string, empty: bool},
     *     old_folder_path: string,
     *     new_folder_path: string,
     *     old_prefix: string,
     *     new_prefix: string
     * } $result
     *
     * @throws Throwable
     */
    private function rewriteReferences(string $scope, array $result): int
    {
        try {
            return $this->mediaReferenceService->rewriteFolderPrefix(
                $scope,
                $result['old_prefix'],
                $result['new_prefix']
            );
        } catch (Throwable $exception) {
            try {
                $this->mediaManagerService->restoreFolder(
                    $scope,
                    $result['new_folder_path'],
                    $result['old_folder_path']
                );
            } catch (DomainException) {
                // Если откат не удался, возвращаем исходную ошибку обновления ссылок.
            }

            throw $exception;
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function scope(array $body): string
    {
        return is_string($body['scope'] ?? null) ? $body['scope'] : 'editor';
    }

    /**
     * @param array<string, mixed> $body
     */
    private function stringValue(array $body, string $key): string
    {
        return is_string($body[$key] ?? null) ? $body[$key] : '';
    }

    private function usageMessage(int $count): string
    {
        $word = $count % 10 === 1 && $count % 100 !== 11 ? 'статье' : 'статьях';

        return sprintf('Файл используется в %d %s. Сначала удалите его из статей.', $count, $word);
    }

    /**
     * @param array{name: string, path: string, size: int, width: int, height: int, modified_at: string} $item
     * @return array{name: string, path: string, size: int, width: int, height: int, modified_at: string, url: string, thumb_url: string, thumb_url_2x: string|null, usages: int}
     */
    private function present(array $item, string $scope, int $usages = 0): array
    {
        $item['url'] = $this->url($item['path']);
        $thumbnails = $this->mediaManagerService->thumbnails($scope, $item['path']);
        $version = $thumbnails['version'] > 0 ? '?v=' . $thumbnails['version'] : '';
        $item['thumb_url'] = ($thumbnails['base'] === null ? $item['url'] : $this->url($thumbnails['base'])) . $version;
        $item['thumb_url_2x'] = $thumbnails['retina'] === null ? null : $this->url($thumbnails['retina']) . $version;
        $item['usages'] = $usages;

        return $item;
    }

    private function url(string $path): string
    {
        $base = rtrim((string) ($this->siteConfig['assets_base'] ?? ''), '/');

        return $base . '/' . ltrim($path, '/');
    }
}
