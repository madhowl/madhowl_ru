<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\AbstractAdminController;
use App\Core\Flash;
use App\Services\AdminActionService;
use App\Services\AdminAttentionService;
use App\Services\AuthService;
use App\Services\MediaLibrarySummaryService;
use App\Services\MediaManagerService;
use App\Services\MediaReferenceService;
use App\Services\MediaTrashService;
use App\Views\FrontView;
use DomainException;
use Laminas\Diactoros\Response;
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
        ?AdminActionService $adminActions = null,
        ?AdminAttentionService $attentionService = null,
        private readonly ?MediaLibrarySummaryService $mediaLibrarySummaryService = null,
    ) {
        parent::__construct($authService, $flash, $frontView, $adminActions, $attentionService);
    }

    public function index(): ResponseInterface
    {
        return $this->adminView('pages/admin/media/index.html.twig', [
            'active_nav' => 'media',
            'page_title' => 'Медиатека',
            'page_subtitle' => 'Обложки статей и книг, изображения из контента',
        ]);
    }

    public function refreshSummary(): ResponseInterface
    {
        $this->invalidateSummary();
        $this->logAction(
            AdminActionService::ACTION_MEDIA_SUMMARY_REFRESH,
            'media',
            null,
            'Принудительное обновление сводки медиатеки',
        );
        $this->flash->add('success', 'Сводка медиатеки обновлена.');

        return $this->redirect('/admin#media-library');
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

        $this->logAction(AdminActionService::ACTION_MEDIA_UPLOAD, 'media', null, (string) ($item['path'] ?? ''));

        $this->invalidateSummary();

        return $this->json(['item' => $this->present($item, $scope)], 201);
    }

    public function updateMetadata(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $scope = $this->scope($body);
        $path = $this->stringValue($body, 'path');
        $alt = $this->stringValue($body, 'alt');
        $caption = $this->stringValue($body, 'caption');

        try {
            $item = $this->mediaManagerService->updateMetadata($scope, $path, $alt, $caption);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        $this->logAction(AdminActionService::ACTION_MEDIA_METADATA, 'media', null, (string) ($item['path'] ?? ''));

        $this->invalidateSummary();

        $usage = $this->mediaReferenceService->usageMap($scope, [$item['path']]);

        return $this->json([
            'item' => $this->present($item, $scope, $usage[$item['path']] ?? 0),
        ]);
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

        $this->logAction(AdminActionService::ACTION_MEDIA_TRASH, 'media', null, $path);

        $this->invalidateSummary();

        return $this->json(['deleted' => true, 'trashed' => true]);
    }

    public function trash(ServerRequestInterface $request): ResponseInterface
    {
        $items = $this->mediaManagerService->trashItems();

        return $this->json([
            'items' => array_map(fn(array $item): array => $this->presentTrash($item), $items),
            'total' => count($items),
            'ttl_days' => MediaTrashService::TTL_DAYS,
        ]);
    }

    public function trashThumbnail(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $id = is_string($query['id'] ?? null) ? $query['id'] : '';
        $path = $this->mediaManagerService->trashThumbnailPath($id);

        if ($path === null) {
            return $this->json(['error' => 'Превью не найдено.'], 404);
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            return $this->json(['error' => 'Превью не найдено.'], 404);
        }

        $response = new Response();
        $response->getBody()->write($contents);

        return $response
            ->withHeader('Content-Type', 'image/webp')
            ->withHeader('Cache-Control', 'private, max-age=86400');
    }

    public function restoreTrash(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $id = $this->stringValue($body, 'id');

        try {
            $result = $this->mediaManagerService->restoreFromTrash($id);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        $this->logAction(AdminActionService::ACTION_MEDIA_RESTORE, 'media', null, (string) ($result['new_path'] ?? $id));

        $this->invalidateSummary();

        $usage = $this->mediaReferenceService->usageMap($result['scope'], [$result['new_path']]);

        return $this->json([
            'item' => $this->present($result['item'], $result['scope'], $usage[$result['new_path']] ?? 0),
            'renamed' => $result['renamed'],
        ]);
    }

    public function deleteTrash(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $id = $this->stringValue($body, 'id');

        try {
            $this->mediaManagerService->deleteTrashItem($id);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        $this->logAction(AdminActionService::ACTION_MEDIA_TRASH_DELETE, 'media', null, $id);

        $this->invalidateSummary();

        return $this->json(['deleted' => true]);
    }

    public function emptyTrash(): ResponseInterface
    {
        $deleted = $this->mediaManagerService->emptyTrash();
        $this->logAction(
            AdminActionService::ACTION_MEDIA_TRASH_EMPTY,
            'media',
            null,
            sprintf('Удалено файлов: %d', $deleted),
        );

        $this->invalidateSummary();

        return $this->json(['deleted' => $deleted]);
    }

    public function bulkDelete(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $scope = $this->scope($body);

        try {
            $paths = $this->bulkPaths($body, 100, 'удалить');
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        $usage = $this->mediaReferenceService->usageMap($scope, $paths);
        $deleted = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($paths as $path) {
            if (($usage[$path] ?? 0) > 0) {
                ++$skipped;

                continue;
            }

            try {
                $this->mediaManagerService->deleteFile($scope, $path);
                ++$deleted;
            } catch (DomainException) {
                ++$failed;
            }
        }

        if ($deleted > 0) {
            $this->logAction(
                AdminActionService::ACTION_MEDIA_BULK_TRASH,
                'media',
                null,
                sprintf('Перемещено в корзину: %d, пропущено: %d, ошибок: %d', $deleted, $skipped, $failed),
            );
            $this->invalidateSummary();
        }

        return $this->json([
            'deleted' => $deleted,
            'skipped' => $skipped,
            'failed' => $failed,
        ]);
    }

    public function bulkMove(ServerRequestInterface $request): ResponseInterface
    {
        $body = $this->body($request);
        $scope = $this->scope($body);
        $target = $this->stringValue($body, 'target');

        try {
            $paths = $this->bulkPaths($body, 50, 'переместить');
            $this->mediaManagerService->folders($scope, $target);
        } catch (DomainException $exception) {
            return $this->json(['error' => $exception->getMessage()], 422);
        }

        $moved = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($paths as $path) {
            try {
                $result = $this->mediaManagerService->moveFile($scope, $path, $target);

                if ($result['old_path'] === $result['new_path']) {
                    ++$skipped;

                    continue;
                }

                $this->rewriteFileReferences($scope, $result);
                ++$moved;
            } catch (Throwable) {
                ++$failed;
            }
        }

        if ($moved > 0) {
            $this->logAction(
                AdminActionService::ACTION_MEDIA_BULK_MOVE,
                'media',
                null,
                sprintf('Перемещено: %d, пропущено: %d, ошибок: %d', $moved, $skipped, $failed),
            );
            $this->invalidateSummary();
        }

        return $this->json([
            'moved' => $moved,
            'skipped' => $skipped,
            'failed' => $failed,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<int, string>
     *
     * @throws DomainException
     */
    private function bulkPaths(array $body, int $limit, string $action): array
    {
        $raw = $body['paths'] ?? null;

        if (!is_array($raw)) {
            throw new DomainException('Не переданы файлы.');
        }

        $paths = [];

        foreach ($raw as $value) {
            if (!is_string($value)) {
                throw new DomainException('Некорректный список файлов.');
            }

            $value = trim($value);

            if ($value !== '') {
                $paths[] = $value;
            }
        }

        $paths = array_values(array_unique($paths));

        if ($paths === []) {
            throw new DomainException('Выберите файлы.');
        }

        if (count($paths) > $limit) {
            throw new DomainException(sprintf('За один раз можно %s не более %d файлов.', $action, $limit));
        }

        return $paths;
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

        $this->logAction(AdminActionService::ACTION_FOLDER_CREATE, 'folder', null, (string) ($folder['path'] ?? $name));

        $this->invalidateSummary();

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

        $this->logAction(AdminActionService::ACTION_FOLDER_DELETE, 'folder', null, $path);

        $this->invalidateSummary();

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

        $this->logAction(
            AdminActionService::ACTION_FOLDER_RENAME,
            'folder',
            null,
            sprintf('%s → %s', $path, (string) ($result['folder']['path'] ?? '')),
        );

        $this->invalidateSummary();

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

        $this->logAction(
            AdminActionService::ACTION_FOLDER_MOVE,
            'folder',
            null,
            sprintf('%s → %s', $path, (string) ($result['folder']['path'] ?? '')),
        );

        $this->invalidateSummary();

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

        $this->logAction(
            AdminActionService::ACTION_MEDIA_RENAME,
            'media',
            null,
            sprintf('%s → %s', $path, (string) ($result['new_path'] ?? '')),
        );

        $this->logAction(
            AdminActionService::ACTION_MEDIA_MOVE,
            'media',
            null,
            sprintf('%s → %s', $path, (string) ($result['new_path'] ?? '')),
        );

        $this->invalidateSummary();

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

        $this->invalidateSummary();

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

    private function invalidateSummary(): void
    {
        $this->mediaLibrarySummaryService?->clearCache();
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
        $word = $count % 10 === 1 && $count % 100 !== 11 ? 'материале' : 'материалах';

        return sprintf('Файл используется в %d %s. Сначала удалите его из материалов.', $count, $word);
    }

    /**
     * @param array{name: string, path: string, size: int, width: int, height: int, modified_at: string} $item
     * @return array{name: string, path: string, size: int, width: int, height: int, modified_at: string, url: string, thumb_url: string, thumb_url_2x: string|null, usages: int, alt: string, caption: string}
     */
    private function present(array $item, string $scope, int $usages = 0): array
    {
        $item['url'] = $this->url($item['path']);
        $thumbnails = $this->mediaManagerService->thumbnails($scope, $item['path']);
        $version = $thumbnails['version'] > 0 ? '?v=' . $thumbnails['version'] : '';
        $item['thumb_url'] = ($thumbnails['base'] === null ? $item['url'] : $this->url($thumbnails['base'])) . $version;
        $item['thumb_url_2x'] = $thumbnails['retina'] === null ? null : $this->url($thumbnails['retina']) . $version;
        $item['usages'] = $usages;
        $metadata = ['alt' => '', 'caption' => ''];

        try {
            $metadata = $this->mediaManagerService->metadata($scope, $item['path']);
        } catch (DomainException) {
            // Если файл успели удалить между чтением списка и метаданных, отдаём пустые поля.
        }

        $item['alt'] = $metadata['alt'];
        $item['caption'] = $metadata['caption'];

        return $item;
    }

    /**
     * @param array{
     *     id: string,
     *     scope: string,
     *     path: string,
     *     name: string,
     *     size: int,
     *     width: int,
     *     height: int,
     *     modified_at: string,
     *     deleted_at: int,
     *     expires_at: int,
     *     stored: string,
     *     alt: string,
     *     caption: string,
     *     has_thumb: bool
     * } $item
     *
     * @return array{
     *     id: string,
     *     scope: string,
     *     path: string,
     *     name: string,
     *     size: int,
     *     width: int,
     *     height: int,
     *     modified_at: string,
     *     deleted_at: string,
     *     expires_at: string,
     *     thumb_url: string|null,
     *     alt: string,
     *     caption: string
     * }
     */
    private function presentTrash(array $item): array
    {
        return [
            'id' => $item['id'],
            'scope' => $item['scope'],
            'path' => $item['path'],
            'name' => $item['name'],
            'size' => $item['size'],
            'width' => $item['width'],
            'height' => $item['height'],
            'modified_at' => $item['modified_at'],
            'deleted_at' => gmdate('c', $item['deleted_at']),
            'expires_at' => gmdate('c', $item['expires_at']),
            'thumb_url' => $item['has_thumb'] ? '/admin/media/trash/thumbnail?id=' . $item['id'] : null,
            'alt' => $item['alt'],
            'caption' => $item['caption'],
        ];
    }

    private function url(string $path): string
    {
        $base = rtrim((string) ($this->siteConfig['assets_base'] ?? ''), '/');

        return $base . '/' . ltrim($path, '/');
    }
}
