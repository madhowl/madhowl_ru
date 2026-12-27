<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Psr\Http\Message\UploadedFileInterface;

final class MediaManagerService
{
    private const array SCOPES = [
        'covers' => 'images/posts',
        'editor' => 'uploads/editor',
    ];

    private const array ALLOWED_TYPES = [
        'image/jpeg' => IMAGETYPE_JPEG,
        'image/png' => IMAGETYPE_PNG,
        'image/webp' => IMAGETYPE_WEBP,
    ];

    private const int MAX_EDITOR_BYTES = 5 * 1024 * 1024;
    private const int MAX_EDITOR_DIMENSION = 1920;
    private const int MAX_SOURCE_DIMENSION = 12_000;
    private const int MAX_SOURCE_PIXELS = 40_000_000;
    private const int MAX_FOLDER_DEPTH = 5;
    private const string FOLDER_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';
    private const string FILE_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]*$/';

    public function __construct(
        private readonly string $projectDir,
        private readonly CoverImageService $coverImageService,
        private readonly MediaThumbnailService $thumbnailService,
        private readonly MediaTrashService $trashService,
        private readonly MediaMetadataService $metadataService,
        private readonly ImageOptimizationService $imageOptimizationService,
    ) {}

    /**
     * @return array<int, array{name: string, path: string, size: int, width: int, height: int, modified_at: string}>
     */
    public function list(
        string $scope,
        string $path = '',
        string $query = '',
        string $sort = 'date',
        string $direction = 'desc',
    ): array {
        $folder = $this->resolveFolder($scope, $path);

        $items = [];

        foreach (new \DirectoryIterator($folder['absolute']) as $file) {
            if (!$file->isFile() || $file->isLink() || !$this->isAllowedExtension($file->getExtension())) {
                continue;
            }

            $item = $this->item($scope, $folder['relative'], $file->getFilename());

            if ($item !== null) {
                $items[] = $item;
            }
        }

        $query = trim($query);

        if ($query !== '') {
            $items = array_values(array_filter(
                $items,
                static fn(array $item): bool => stripos($item['name'], $query) !== false
            ));
        }

        $sort = in_array($sort, ['date', 'name', 'size'], true) ? $sort : 'date';
        $sign = $direction === 'asc' ? 1 : -1;

        usort(
            $items,
            static function (array $left, array $right) use ($sort, $sign): int {
                $comparison = match ($sort) {
                    'name' => strnatcasecmp($left['name'], $right['name']),
                    'size' => $left['size'] <=> $right['size'],
                    default => $left['modified_at'] <=> $right['modified_at'],
                };

                if ($comparison === 0) {
                    return strcasecmp($left['name'], $right['name']);
                }

                return $comparison * $sign;
            }
        );

        return $items;
    }

    /**
     * Все файлы раздела медиатеки, включая вложенные папки.
     *
     * @return array<int, array{name: string, path: string, size: int, width: int, height: int, modified_at: string}>
     */
    public function allFiles(string $scope): array
    {
        $items = $this->list($scope);

        foreach ($this->folderTree($scope) as $folder) {
            foreach ($this->list($scope, $folder['path']) as $item) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @return array{base: string|null, retina: string|null, version: int}
     */
    public function thumbnails(string $scope, string $path): array
    {
        try {
            return $this->thumbnailService->ensureAll($scope, $path);
        } catch (\Throwable) {
            return ['base' => null, 'retina' => null, 'version' => 0];
        }
    }

    /**
     * Относительный путь базового превью или null, если превью не требуется.
     */
    public function thumbnail(string $scope, string $path): ?string
    {
        return $this->thumbnails($scope, $path)['base'];
    }

    /**
     * @return array{alt: string, caption: string}
     *
     * @throws DomainException
     */
    public function metadata(string $scope, string $path): array
    {
        $this->resolveFile($scope, $path);

        return $this->metadataService->get($scope, $path);
    }

    /**
     * @return array{name: string, path: string, size: int, width: int, height: int, modified_at: string}
     *
     * @throws DomainException
     */
    public function updateMetadata(string $scope, string $path, string $alt, string $caption): array
    {
        $this->resolveFile($scope, $path);
        $this->metadataService->save($scope, $path, $alt, $caption);
        $relative = $this->relativeToScope($scope, $path);
        $item = $this->item($scope, $this->parentPath($relative), basename($relative));

        if ($item === null) {
            throw new DomainException('Не удалось прочитать файл.');
        }

        return $item;
    }

    /**
     * @return array<int, array{name: string, path: string, empty: bool}>
     */
    public function folders(string $scope, string $path = ''): array
    {
        $folder = $this->resolveFolder($scope, $path);
        $folders = [];

        foreach (new \DirectoryIterator($folder['absolute']) as $entry) {
            if (!$entry->isDir() || $entry->isDot() || $entry->isLink() || !$this->isValidFolderName($entry->getFilename())) {
                continue;
            }

            $relative = $this->joinPath($folder['relative'], $entry->getFilename());
            $folders[] = [
                'name' => $entry->getFilename(),
                'path' => $relative,
                'empty' => $this->isFolderEmpty($entry->getPathname()),
            ];
        }

        usort(
            $folders,
            static fn(array $left, array $right): int => strcasecmp($left['name'], $right['name'])
        );

        return $folders;
    }

    /**
     * @return array<int, array{name: string, path: string, depth: int}>
     */
    public function folderTree(string $scope): array
    {
        $folder = $this->resolveFolder($scope, '');
        $folders = [];
        $this->collectFolders($folder['absolute'], '', 0, $folders);

        usort(
            $folders,
            static fn(array $left, array $right): int => strcasecmp($left['path'], $right['path'])
        );

        return $folders;
    }

    /**
     * @return array{name: string, path: string, empty: bool}
     *
     * @throws DomainException
     */
    public function createFolder(string $scope, string $path, string $name): array
    {
        $parent = $this->resolveFolder($scope, $path);
        $name = $this->validateFolderName($name);
        $depth = $this->folderDepth($parent['relative']) + 1;

        if ($depth > self::MAX_FOLDER_DEPTH) {
            throw new DomainException('Превышена максимальная вложенность папок.');
        }

        $absolute = $parent['absolute'] . '/' . $name;

        if ($this->folderNameExists($parent['absolute'], $name)) {
            throw new DomainException('Папка с таким именем уже существует.');
        }

        if (!mkdir($absolute, 0o775) && !is_dir($absolute)) {
            throw new DomainException('Не удалось создать папку.');
        }

        return [
            'name' => $name,
            'path' => $this->joinPath($parent['relative'], $name),
            'empty' => true,
        ];
    }

    /**
     * @throws DomainException
     */
    public function deleteFolder(string $scope, string $path): void
    {
        $folder = $this->resolveFolder($scope, $path);

        if ($folder['relative'] === '') {
            throw new DomainException('Нельзя удалить корневую папку.');
        }

        if (!$this->isFolderEmpty($folder['absolute'])) {
            throw new DomainException('Папка не пуста. Сначала удалите файлы и вложенные папки.');
        }

        if (!rmdir($folder['absolute'])) {
            throw new DomainException('Не удалось удалить папку.');
        }

        $this->metadataService->deleteFolder($scope, $folder['relative']);
        $this->thumbnailService->deleteFolder($scope, $folder['relative']);
    }

    /**
     * @return array{
     *     folder: array{name: string, path: string, empty: bool},
     *     old_folder_path: string,
     *     new_folder_path: string,
     *     old_prefix: string,
     *     new_prefix: string
     * }
     *
     * @throws DomainException
     */
    public function renameFolder(string $scope, string $path, string $name): array
    {
        $folder = $this->resolveFolder($scope, $path);

        if ($folder['relative'] === '') {
            throw new DomainException('Нельзя переименовать корневую папку.');
        }

        $name = $this->validateFolderName($name);
        $currentName = basename($folder['relative']);

        if ($name === $currentName) {
            return $this->folderMutationResult($scope, $folder['relative'], $folder['relative'], $name);
        }

        $parentRelative = $this->parentPath($folder['relative']);
        $parentAbsolute = $folder['absolute'];
        $parentAbsolute = substr($parentAbsolute, 0, -(strlen($currentName) + 1));

        if ($this->folderNameExists($parentAbsolute, $name, $currentName)) {
            throw new DomainException('Папка с таким именем уже существует.');
        }

        $newRelative = $this->joinPath($parentRelative, $name);
        $newAbsolute = $folder['absolute'];
        $newAbsolute = substr($newAbsolute, 0, -(strlen($currentName) + 1)) . '/' . $name;

        if (!rename($folder['absolute'], $newAbsolute)) {
            throw new DomainException('Не удалось переименовать папку.');
        }

        try {
            $this->metadataService->moveFolder($scope, $folder['relative'], $newRelative);
        } catch (DomainException $exception) {
            @rename($newAbsolute, $folder['absolute']);

            throw $exception;
        }

        $this->thumbnailService->deleteFolder($scope, $folder['relative']);

        return $this->folderMutationResult($scope, $folder['relative'], $newRelative, $name);
    }

    /**
     * @return array{
     *     folder: array{name: string, path: string, empty: bool},
     *     old_folder_path: string,
     *     new_folder_path: string,
     *     old_prefix: string,
     *     new_prefix: string
     * }
     *
     * @throws DomainException
     */
    public function moveFolder(string $scope, string $path, string $target): array
    {
        $folder = $this->resolveFolder($scope, $path);

        if ($folder['relative'] === '') {
            throw new DomainException('Нельзя переместить корневую папку.');
        }

        $destination = $this->resolveFolder($scope, $target);
        $targetRelative = $destination['relative'];
        $sourceRelative = $folder['relative'];

        if ($targetRelative === $sourceRelative || str_starts_with($targetRelative . '/', $sourceRelative . '/')) {
            throw new DomainException('Нельзя переместить папку в саму себя или вложенную папку.');
        }

        $name = basename($sourceRelative);
        $newRelative = $this->joinPath($targetRelative, $name);

        if ($newRelative === $sourceRelative) {
            return $this->folderMutationResult($scope, $sourceRelative, $newRelative, $name);
        }

        $depth = $this->folderDepth($targetRelative) + 1 + $this->subtreeDepth($folder['absolute']);

        if ($depth > self::MAX_FOLDER_DEPTH) {
            throw new DomainException('Превышена максимальная вложенность папок.');
        }

        if ($this->folderNameExists($destination['absolute'], $name)) {
            throw new DomainException('В папке назначения уже есть папка с таким именем.');
        }

        $newAbsolute = $destination['absolute'] . '/' . $name;

        if (!rename($folder['absolute'], $newAbsolute)) {
            throw new DomainException('Не удалось переместить папку.');
        }

        try {
            $this->metadataService->moveFolder($scope, $sourceRelative, $newRelative);
        } catch (DomainException $exception) {
            @rename($newAbsolute, $folder['absolute']);

            throw $exception;
        }

        $this->thumbnailService->deleteFolder($scope, $sourceRelative);

        return $this->folderMutationResult($scope, $sourceRelative, $newRelative, $name);
    }

    /**
     * Откатывает rename/move, если после файловой операции не удалось обновить ссылки в статьях.
     *
     * @throws DomainException
     */
    public function restoreFolder(string $scope, string $currentPath, string $originalPath): void
    {
        $current = $this->resolveFolder($scope, $currentPath);
        $normalizedOriginal = $this->normalizeFolderPath($originalPath);

        if ($normalizedOriginal === '') {
            throw new DomainException('Некорректный исходный путь папки.');
        }

        $parentRelative = $this->parentPath($normalizedOriginal);
        $parent = $this->resolveFolder($scope, $parentRelative);
        $originalAbsolute = $this->projectDir . '/public/' . $this->scopeRoot($scope) . '/' . $normalizedOriginal;

        if (file_exists($originalAbsolute)) {
            throw new DomainException('Не удалось восстановить исходное имя папки.');
        }

        if (!rename($current['absolute'], $originalAbsolute)) {
            throw new DomainException('Не удалось восстановить исходное имя папки.');
        }

        $this->metadataService->moveFolder($scope, $currentPath, $normalizedOriginal);
    }

    /**
     * @return array{name: string, path: string, size: int, width: int, height: int, modified_at: string}
     *
     * @throws DomainException
     */
    public function upload(string $scope, ?UploadedFileInterface $file, string $path = ''): array
    {
        $folder = $this->resolveFolder($scope, $path);

        $uploadedPath = $scope === 'covers'
            ? $this->coverImageService->store($file, $folder['relative'])
            : $this->storeEditorImage($file, $folder['relative']);

        if ($uploadedPath === null) {
            throw new DomainException('Файл не выбран.');
        }

        $item = $this->item($scope, $folder['relative'], basename($uploadedPath));

        if ($item === null) {
            throw new DomainException('Не удалось прочитать загруженный файл.');
        }

        return $item;
    }

    /**
     * @throws DomainException
     */
    public function deleteFile(string $scope, string $path): void
    {
        $absolute = $this->resolveFile($scope, $path);
        $relative = $this->relativeToScope($scope, $path);
        $item = $this->item($scope, $this->parentPath($relative), basename($relative));

        if ($item === null) {
            throw new DomainException('Не удалось прочитать файл.');
        }

        $publicThumbnail = null;

        try {
            $thumbnails = $this->thumbnailService->ensureAll($scope, $path);

            if ($thumbnails['base'] !== null) {
                $candidate = $this->projectDir . '/public/' . $thumbnails['base'];

                if (is_file($candidate) && !is_link($candidate)) {
                    $publicThumbnail = $candidate;
                }
            }
        } catch (\Throwable) {
            $publicThumbnail = null;
        }

        $metadata = $this->metadataService->get($scope, $path);
        $this->trashService->put($scope, $path, $item, $absolute, $publicThumbnail, $metadata);
        $this->metadataService->delete($scope, $path);
        $this->thumbnailService->delete($scope, $path);
    }

    /**
     * @return array<int, array{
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
     * }>
     */
    public function trashItems(): array
    {
        return $this->trashService->all();
    }

    /**
     * @return array{
     *     scope: string,
     *     item: array{name: string, path: string, size: int, width: int, height: int, modified_at: string},
     *     new_path: string,
     *     renamed: bool
     * }
     *
     * @throws DomainException
     */
    public function restoreFromTrash(string $id): array
    {
        $record = $this->trashService->get($id);

        if ($record === null) {
            throw new DomainException('Файл в корзине не найден.');
        }

        $scope = $record['scope'];
        $this->scopeRoot($scope);
        $relative = $this->relativeToScope($scope, $record['path']);
        $segments = explode('/', $relative);

        if (in_array('', $segments, true)) {
            throw new DomainException('Некорректный путь файла.');
        }

        $filename = (string) array_pop($segments);
        $folderRelative = implode('/', $segments);

        if (!$this->isValidFileName($filename) || !$this->isAllowedExtension(pathinfo($filename, PATHINFO_EXTENSION))) {
            throw new DomainException('Некорректный путь файла.');
        }

        $folderAbsolute = $this->ensureRestoreFolder($scope, $folderRelative);
        $name = $filename;
        $renamed = false;

        if ($this->folderNameExists($folderAbsolute, $name)) {
            $renamed = true;
            $extension = pathinfo($filename, PATHINFO_EXTENSION);
            $base = substr($filename, 0, -(strlen($extension) + 1));
            $number = 1;

            while (true) {
                $suffix = '-restored-' . $number . '.' . $extension;
                $candidate = substr($base, 0, max(1, 120 - strlen($suffix))) . $suffix;

                if (!$this->folderNameExists($folderAbsolute, $candidate)) {
                    $name = $candidate;
                    break;
                }

                ++$number;

                if ($number > 10_000) {
                    throw new DomainException('Не удалось подобрать имя для восстановления.');
                }
            }
        }

        $this->trashService->restoreTo($id, $folderAbsolute . '/' . $name);
        $newPath = $this->joinPath($this->scopeRoot($scope), $this->joinPath($folderRelative, $name));
        $this->metadataService->save($scope, $newPath, $record['alt'], $record['caption']);
        $item = $this->item($scope, $folderRelative, $name);

        if ($item === null) {
            throw new DomainException('Не удалось прочитать восстановленный файл.');
        }

        return [
            'scope' => $scope,
            'item' => $item,
            'new_path' => $newPath,
            'renamed' => $renamed,
        ];
    }

    /**
     * @throws DomainException
     */
    public function deleteTrashItem(string $id): void
    {
        $this->trashService->delete($id);
    }

    public function emptyTrash(): int
    {
        return $this->trashService->empty();
    }

    public function trashThumbnailPath(string $id): ?string
    {
        return $this->trashService->thumbnailPath($id);
    }

    /**
     * @return array{old_path: string, new_path: string, item: array{name: string, path: string, size: int, width: int, height: int, modified_at: string}}
     *
     * @throws DomainException
     */
    public function renameFile(string $scope, string $path, string $name): array
    {
        $absolute = $this->resolveFile($scope, $path);
        $relative = $this->relativeToScope($scope, $path);
        $folderRelative = $this->parentPath($relative);
        $currentName = basename($absolute);
        $extension = strtolower(pathinfo($currentName, PATHINFO_EXTENSION));
        $name = $this->validateFileName($name, $extension);

        if (strcasecmp($name, $currentName) === 0) {
            $item = $this->item($scope, $folderRelative, $currentName);

            if ($item === null) {
                throw new DomainException('Не удалось прочитать файл.');
            }

            return ['old_path' => $path, 'new_path' => $path, 'item' => $item];
        }

        $directory = dirname($absolute);

        if ($this->folderNameExists($directory, $name, $currentName)) {
            throw new DomainException('Файл с таким именем уже существует.');
        }

        $newAbsolute = $directory . '/' . $name;

        if (!rename($absolute, $newAbsolute)) {
            throw new DomainException('Не удалось переименовать файл.');
        }

        $newPath = $this->joinPath($this->scopeRoot($scope), $this->joinPath($folderRelative, $name));

        try {
            $this->metadataService->moveFile($scope, $path, $newPath);
        } catch (DomainException $exception) {
            @rename($newAbsolute, $absolute);

            throw $exception;
        }

        $item = $this->item($scope, $folderRelative, $name);

        if ($item === null) {
            throw new DomainException('Не удалось прочитать переименованный файл.');
        }

        $this->thumbnailService->delete($scope, $path);

        return ['old_path' => $path, 'new_path' => $newPath, 'item' => $item];
    }

    /**
     * @return array{old_path: string, new_path: string, item: array{name: string, path: string, size: int, width: int, height: int, modified_at: string}}
     *
     * @throws DomainException
     */
    public function moveFile(string $scope, string $path, string $target): array
    {
        $absolute = $this->resolveFile($scope, $path);
        $relative = $this->relativeToScope($scope, $path);
        $sourceFolder = $this->parentPath($relative);
        $name = basename($absolute);
        $destination = $this->resolveFolder($scope, $target);
        $targetRelative = $destination['relative'];

        if ($targetRelative === $sourceFolder) {
            $item = $this->item($scope, $sourceFolder, $name);

            if ($item === null) {
                throw new DomainException('Не удалось прочитать файл.');
            }

            return ['old_path' => $path, 'new_path' => $path, 'item' => $item];
        }

        if ($this->folderNameExists($destination['absolute'], $name)) {
            throw new DomainException('В папке назначения уже есть файл с таким именем.');
        }

        $newAbsolute = $destination['absolute'] . '/' . $name;

        if (!rename($absolute, $newAbsolute)) {
            throw new DomainException('Не удалось переместить файл.');
        }

        $newPath = $this->joinPath($this->scopeRoot($scope), $this->joinPath($targetRelative, $name));

        try {
            $this->metadataService->moveFile($scope, $path, $newPath);
        } catch (DomainException $exception) {
            @rename($newAbsolute, $absolute);

            throw $exception;
        }

        $item = $this->item($scope, $targetRelative, $name);

        if ($item === null) {
            throw new DomainException('Не удалось прочитать перемещённый файл.');
        }

        $this->thumbnailService->delete($scope, $path);

        return ['old_path' => $path, 'new_path' => $newPath, 'item' => $item];
    }

    /**
     * Откатывает rename/move файла, если не удалось обновить ссылки в статьях.
     *
     * @throws DomainException
     */
    public function restoreFilePath(string $scope, string $currentPath, string $originalPath): void
    {
        $currentAbsolute = $this->resolveFile($scope, $currentPath);
        $originalRelative = $this->relativeToScope($scope, $originalPath);
        $folder = $this->resolveFolder($scope, $this->parentPath($originalRelative));
        $name = basename($originalRelative);
        $absolute = $folder['absolute'] . '/' . $name;

        if (file_exists($absolute)) {
            throw new DomainException('Не удалось восстановить исходное имя файла.');
        }

        if (!rename($currentAbsolute, $absolute)) {
            throw new DomainException('Не удалось восстановить исходное имя файла.');
        }

        $this->metadataService->moveFile($scope, $currentPath, $originalPath);
    }

    public function normalizeCoverPath(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }

        $path = str_replace('\\', '/', trim($path));

        try {
            $this->resolveFile('covers', $path);
        } catch (DomainException) {
            return null;
        }

        return $path;
    }

    /**
     * @return array{name: string, path: string, size: int, width: int, height: int, modified_at: string}|null
     */
    private function item(string $scope, string $folder, string $filename): ?array
    {
        $root = $this->scopeRoot($scope);
        $relative = $this->joinPath($root, $this->joinPath($folder, $filename));
        $absolutePath = $this->projectDir . '/public/' . $relative;

        if (!is_file($absolutePath) || is_link($absolutePath) || !$this->isAllowedExtension(pathinfo($filename, PATHINFO_EXTENSION))) {
            return null;
        }

        $size = @getimagesize($absolutePath);

        if ($size === false) {
            return null;
        }

        return [
            'name' => $filename,
            'path' => $relative,
            'size' => (int) filesize($absolutePath),
            'width' => (int) $size[0],
            'height' => (int) $size[1],
            'modified_at' => gmdate('c', (int) filemtime($absolutePath)),
        ];
    }

    /**
     * @throws DomainException
     */
    private function storeEditorImage(?UploadedFileInterface $file, string $folder): string
    {
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            throw new DomainException('Файл не выбран.');
        }

        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new DomainException('Не удалось загрузить изображение (код ошибки: ' . $file->getError() . ').');
        }

        $stream = $file->getStream();
        $stream->rewind();
        $contents = $stream->getContents();

        if ($contents === '') {
            throw new DomainException('Файл пуст.');
        }

        if (strlen($contents) > self::MAX_EDITOR_BYTES || (int) ($file->getSize() ?? 0) > self::MAX_EDITOR_BYTES) {
            throw new DomainException('Размер изображения не должен превышать 5 МБ.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        $imageInfo = @getimagesizefromstring($contents);

        if (
            $imageInfo === false
            || !is_string($mime)
            || !isset(self::ALLOWED_TYPES[$mime])
            || $imageInfo[2] !== self::ALLOWED_TYPES[$mime]
        ) {
            throw new DomainException('Поддерживаются изображения JPEG, PNG и WebP.');
        }

        $sourceWidth = (int) $imageInfo[0];
        $sourceHeight = (int) $imageInfo[1];

        if (
            $sourceWidth > self::MAX_SOURCE_DIMENSION
            || $sourceHeight > self::MAX_SOURCE_DIMENSION
            || $sourceWidth * $sourceHeight > self::MAX_SOURCE_PIXELS
        ) {
            throw new DomainException('Изображение слишком большое по размерам.');
        }

        $source = @imagecreatefromstring($contents);

        if ($source === false) {
            throw new DomainException('Поддерживаются изображения JPEG, PNG и WebP.');
        }

        $scale = min(1.0, self::MAX_EDITOR_DIMENSION / max($sourceWidth, $sourceHeight));
        $targetWidth = max(1, (int) round($sourceWidth * $scale));
        $targetHeight = max(1, (int) round($sourceHeight * $scale));
        $target = imagecreatetruecolor($targetWidth, $targetHeight);

        if ($target === false) {
            imagedestroy($source);

            throw new DomainException('Не удалось подготовить изображение.');
        }

        if ($imageInfo[2] === IMAGETYPE_JPEG) {
            $background = imagecolorallocate($target, 255, 255, 255);

            if ($background !== false) {
                imagefill($target, 0, 0, $background);
            }
        } else {
            imagealphablending($target, false);
            imagesavealpha($target, true);
            $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);

            if ($transparent !== false) {
                imagefilledrectangle($target, 0, 0, $targetWidth, $targetHeight, $transparent);
            }
        }

        imagecopyresampled(
            $target,
            $source,
            0,
            0,
            0,
            0,
            $targetWidth,
            $targetHeight,
            $sourceWidth,
            $sourceHeight
        );

        $encoded = $this->imageOptimizationService->encode(
            $target,
            $imageInfo[2],
            ImageOptimizationService::EDITOR_MAX_OUTPUT_BYTES
        );

        imagedestroy($source);
        imagedestroy($target);

        $directory = $this->projectDir . '/public/uploads/editor'
            . ($folder !== '' ? '/' . $folder : '');

        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new DomainException('Не удалось создать каталог для изображений.');
        }

        $filename = bin2hex(random_bytes(12)) . '.' . $encoded['extension'];
        $absolutePath = $directory . '/' . $filename;

        if (@file_put_contents($absolutePath, $encoded['bytes']) === false) {
            throw new DomainException('Не удалось сохранить изображение.');
        }

        return $this->joinPath('uploads/editor', $this->joinPath($folder, $filename));
    }

    /**
     * @return array{
     *     folder: array{name: string, path: string, empty: bool},
     *     old_folder_path: string,
     *     new_folder_path: string,
     *     old_prefix: string,
     *     new_prefix: string
     * }
     */
    private function folderMutationResult(string $scope, string $oldPath, string $newPath, string $name): array
    {
        $root = $this->scopeRoot($scope);
        $absolute = $this->projectDir . '/public/' . $root . '/' . $newPath;

        return [
            'folder' => [
                'name' => $name,
                'path' => $newPath,
                'empty' => $this->isFolderEmpty($absolute),
            ],
            'old_folder_path' => $oldPath,
            'new_folder_path' => $newPath,
            'old_prefix' => $this->joinPath($root, $oldPath) . '/',
            'new_prefix' => $this->joinPath($root, $newPath) . '/',
        ];
    }

    /**
     * @param array<int, array{name: string, path: string, depth: int}> $folders
     */
    private function collectFolders(string $absolute, string $relative, int $depth, array &$folders): void
    {
        foreach (new \DirectoryIterator($absolute) as $entry) {
            if (!$entry->isDir() || $entry->isDot() || $entry->isLink() || !$this->isValidFolderName($entry->getFilename())) {
                continue;
            }

            $childRelative = $this->joinPath($relative, $entry->getFilename());
            $folders[] = [
                'name' => $entry->getFilename(),
                'path' => $childRelative,
                'depth' => $depth + 1,
            ];

            if ($depth + 1 < self::MAX_FOLDER_DEPTH) {
                $this->collectFolders($entry->getPathname(), $childRelative, $depth + 1, $folders);
            }
        }
    }

    /**
     * @return array{scope: string, relative: string, absolute: string}
     *
     * @throws DomainException
     */
    private function resolveFolder(string $scope, string $path): array
    {
        $rootRelative = $this->scopeRoot($scope);
        $rootAbsolute = $this->ensureScopeRoot($rootRelative);
        $relative = $this->normalizeFolderPath($path);
        $absolute = $relative === '' ? $rootAbsolute : $rootAbsolute . '/' . $relative;

        if (!is_dir($absolute)) {
            throw new DomainException('Папка не найдена.');
        }

        $rootReal = realpath($rootAbsolute);
        $absoluteReal = realpath($absolute);

        if (
            $rootReal === false
            || $absoluteReal === false
            || ($absoluteReal !== $rootReal && !str_starts_with($absoluteReal, $rootReal . DIRECTORY_SEPARATOR))
        ) {
            throw new DomainException('Некорректный путь папки.');
        }

        $this->assertNoSymlink($rootAbsolute, $relative);

        return [
            'scope' => $scope,
            'relative' => $relative,
            'absolute' => $absolute,
        ];
    }

    /**
     * @throws DomainException
     */
    private function resolveFile(string $scope, string $path): string
    {
        $rootRelative = $this->scopeRoot($scope);
        $path = str_replace('\\', '/', trim($path));

        if ($path === '' || str_starts_with($path, '/')) {
            throw new DomainException('Некорректный путь файла.');
        }

        if (!str_starts_with($path, $rootRelative . '/')) {
            throw new DomainException('Некорректный путь файла.');
        }

        $relative = substr($path, strlen($rootRelative) + 1);
        $segments = explode('/', $relative);

        if (in_array('', $segments, true)) {
            throw new DomainException('Некорректный путь файла.');
        }

        $filename = (string) array_pop($segments);
        $folderPath = implode('/', $segments);

        if (
            !$this->isValidFileName($filename)
            || !$this->isAllowedExtension(pathinfo($filename, PATHINFO_EXTENSION))
        ) {
            throw new DomainException('Некорректный путь файла.');
        }

        $folder = $this->resolveFolder($scope, $folderPath);
        $absolute = $folder['absolute'] . '/' . $filename;

        if (is_link($absolute) || !is_file($absolute)) {
            throw new DomainException('Файл не найден.');
        }

        $rootReal = realpath($this->projectDir . '/public/' . $rootRelative);
        $absoluteReal = realpath($absolute);

        if (
            $rootReal === false
            || $absoluteReal === false
            || !str_starts_with($absoluteReal, $rootReal . DIRECTORY_SEPARATOR)
        ) {
            throw new DomainException('Некорректный путь файла.');
        }

        return $absolute;
    }

    /**
     * @throws DomainException
     */
    private function normalizeFolderPath(string $path): string
    {
        $path = trim($path);

        if ($path === '') {
            return '';
        }

        if (str_contains($path, '\\') || str_contains($path, "\0")) {
            throw new DomainException('Некорректный путь папки.');
        }

        if (str_starts_with($path, '/')) {
            throw new DomainException('Некорректный путь папки.');
        }

        $path = rtrim($path, '/');
        $segments = explode('/', $path);

        if ($segments === [] || count($segments) > self::MAX_FOLDER_DEPTH) {
            throw new DomainException('Некорректная вложенность папок.');
        }

        foreach ($segments as $segment) {
            if (!$this->isValidFolderName($segment)) {
                throw new DomainException('Некорректное имя папки.');
            }
        }

        return implode('/', $segments);
    }

    /**
     * @throws DomainException
     */
    private function relativeToScope(string $scope, string $path): string
    {
        $root = $this->scopeRoot($scope);
        $path = str_replace('\\', '/', trim($path));

        if (!str_starts_with($path, $root . '/')) {
            throw new DomainException('Некорректный путь файла.');
        }

        return substr($path, strlen($root) + 1);
    }

    private function validateFileName(string $name, string $extension): string
    {
        $name = trim($name);

        if ($name === '') {
            throw new DomainException('Имя файла не может быть пустым.');
        }

        if (str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, "\0")) {
            throw new DomainException('Некорректное имя файла.');
        }

        $given = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (str_contains($name, '.')) {
            if ($given !== $extension) {
                throw new DomainException('Расширение файла менять нельзя.');
            }
        } else {
            $name .= '.' . $extension;
        }

        if (strlen($name) > 120 || str_starts_with($name, '.') || !$this->isValidFileName($name)) {
            throw new DomainException(
                'Имя файла может содержать только латинские буквы, цифры, точки, дефисы и подчёркивания (до 120 символов).'
            );
        }

        return $name;
    }

    private function validateFolderName(string $name): string
    {
        $name = trim($name);

        if (!$this->isValidFolderName($name)) {
            throw new DomainException(
                'Имя папки может содержать только латинские буквы, цифры, дефисы и подчёркивания (до 64 символов).'
            );
        }

        return $name;
    }

    private function isValidFolderName(string $name): bool
    {
        return preg_match(self::FOLDER_NAME_PATTERN, $name) === 1;
    }

    private function isValidFileName(string $name): bool
    {
        return preg_match(self::FILE_NAME_PATTERN, $name) === 1;
    }

    private function isAllowedExtension(string $extension): bool
    {
        return in_array(strtolower($extension), ['jpg', 'jpeg', 'png', 'webp'], true);
    }

    private function isFolderEmpty(string $absolute): bool
    {
        $entries = scandir($absolute);

        return $entries === false || count($entries) <= 2;
    }

    private function folderNameExists(string $directory, string $name, ?string $except = null): bool
    {
        $entries = scandir($directory);

        if ($entries === false) {
            return false;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            if ($except !== null && strcasecmp($entry, $except) === 0) {
                continue;
            }

            if (strcasecmp($entry, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    private function folderDepth(string $path): int
    {
        return $path === '' ? 0 : count(explode('/', $path));
    }

    private function subtreeDepth(string $absolute): int
    {
        $max = 0;

        foreach (new \DirectoryIterator($absolute) as $entry) {
            if (!$entry->isDir() || $entry->isDot() || $entry->isLink() || !$this->isValidFolderName($entry->getFilename())) {
                continue;
            }

            $max = max($max, 1 + $this->subtreeDepth($entry->getPathname()));
        }

        return $max;
    }

    private function parentPath(string $path): string
    {
        $position = strrpos($path, '/');

        return $position === false ? '' : substr($path, 0, $position);
    }

    private function joinPath(string $left, string $right): string
    {
        if ($left === '') {
            return $right;
        }

        if ($right === '') {
            return $left;
        }

        return $left . '/' . $right;
    }

    /**
     * @throws DomainException
     */
    private function ensureRestoreFolder(string $scope, string $folderPath): string
    {
        $root = $this->ensureScopeRoot($this->scopeRoot($scope));
        $relative = $this->normalizeFolderPath($folderPath);

        if ($relative === '') {
            return $root;
        }

        $current = $root;

        foreach (explode('/', $relative) as $segment) {
            $current .= '/' . $segment;

            if (is_link($current)) {
                throw new DomainException('Символические ссылки в медиатеке не поддерживаются.');
            }

            if (file_exists($current)) {
                if (!is_dir($current)) {
                    throw new DomainException('Не удалось восстановить папку файла.');
                }

                continue;
            }

            if (!@mkdir($current, 0o775) && !is_dir($current)) {
                throw new DomainException('Не удалось восстановить папку файла.');
            }
        }

        $rootReal = realpath($root);
        $currentReal = realpath($current);

        if (
            $rootReal === false
            || $currentReal === false
            || !str_starts_with($currentReal, $rootReal . DIRECTORY_SEPARATOR)
        ) {
            throw new DomainException('Некорректный путь папки.');
        }

        $this->assertNoSymlink($root, $relative);

        return $current;
    }

    /**
     * @throws DomainException
     */
    private function ensureScopeRoot(string $rootRelative): string
    {
        $root = $this->projectDir . '/public/' . $rootRelative;

        if (!is_dir($root) && !mkdir($root, 0o775, true) && !is_dir($root)) {
            throw new DomainException('Не удалось создать каталог медиатеки.');
        }

        return $root;
    }

    /**
     * @throws DomainException
     */
    private function assertNoSymlink(string $rootAbsolute, string $relative): void
    {
        if ($relative === '') {
            return;
        }

        $current = $rootAbsolute;

        foreach (explode('/', $relative) as $segment) {
            $current .= '/' . $segment;

            if (is_link($current)) {
                throw new DomainException('Символические ссылки в медиатеке не поддерживаются.');
            }
        }
    }

    /**
     * @throws DomainException
     */
    private function scopeRoot(string $scope): string
    {
        if (!isset(self::SCOPES[$scope])) {
            throw new DomainException('Неизвестный раздел медиатеки.');
        }

        return self::SCOPES[$scope];
    }
}
