<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use App\Core\Pagination\Page;
use App\Core\RequestContext;
use App\Filters\AuditLogFilter;
use App\Models\AdminAction;
use App\Models\User;
use App\Repositories\AdminActionRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Throwable;

final class AdminActionService
{
    public const string ACTION_AUTH_LOGIN = 'auth.login';
    public const string ACTION_AUTH_LOGOUT = 'auth.logout';
    public const string ACTION_PROFILE_UPDATE = 'profile.update';
    public const string ACTION_USER_CREATE = 'user.create';
    public const string ACTION_USER_UPDATE = 'user.update';
    public const string ACTION_USER_DELETE = 'user.delete';
    public const string ACTION_ARTICLE_CREATE = 'article.create';
    public const string ACTION_ARTICLE_UPDATE = 'article.update';
    public const string ACTION_ARTICLE_PUBLISH = 'article.publish';
    public const string ACTION_ARTICLE_UNPUBLISH = 'article.unpublish';
    public const string ACTION_ARTICLE_TRASH = 'article.trash';
    public const string ACTION_ARTICLE_RESTORE = 'article.restore';
    public const string ACTION_ARTICLE_FORCE_DELETE = 'article.force_delete';
    public const string ACTION_ARTICLE_REPLACE_CATEGORIES = 'article.replace_categories';
    public const string ACTION_ARTICLE_BULK = 'article.bulk';
    public const string ACTION_BOOK_CREATE = 'book.create';
    public const string ACTION_BOOK_UPDATE = 'book.update';
    public const string ACTION_BOOK_PUBLISH = 'book.publish';
    public const string ACTION_BOOK_UNPUBLISH = 'book.unpublish';
    public const string ACTION_BOOK_TRASH = 'book.trash';
    public const string ACTION_BOOK_RESTORE = 'book.restore';
    public const string ACTION_BOOK_FORCE_DELETE = 'book.force_delete';
    public const string ACTION_BOOK_BULK = 'book.bulk';
    public const string ACTION_CHAPTER_CREATE = 'chapter.create';
    public const string ACTION_CHAPTER_UPDATE = 'chapter.update';
    public const string ACTION_CHAPTER_TRASH = 'chapter.trash';
    public const string ACTION_CHAPTER_RESTORE = 'chapter.restore';
    public const string ACTION_CHAPTER_FORCE_DELETE = 'chapter.force_delete';
    public const string ACTION_PAGE_CREATE = 'page.create';
    public const string ACTION_PAGE_UPDATE = 'page.update';
    public const string ACTION_PAGE_TRASH = 'page.trash';
    public const string ACTION_PAGE_RESTORE = 'page.restore';
    public const string ACTION_PAGE_FORCE_DELETE = 'page.force_delete';
    public const string ACTION_CATEGORY_CREATE = 'category.create';
    public const string ACTION_CATEGORY_UPDATE = 'category.update';
    public const string ACTION_CATEGORY_DELETE = 'category.delete';
    public const string ACTION_TAG_CREATE = 'tag.create';
    public const string ACTION_TAG_UPDATE = 'tag.update';
    public const string ACTION_TAG_DELETE = 'tag.delete';
    public const string ACTION_MEDIA_UPLOAD = 'media.upload';
    public const string ACTION_MEDIA_METADATA = 'media.metadata';
    public const string ACTION_MEDIA_TRASH = 'media.trash';
    public const string ACTION_MEDIA_BULK_TRASH = 'media.bulk_trash';
    public const string ACTION_MEDIA_RESTORE = 'media.restore';
    public const string ACTION_MEDIA_TRASH_DELETE = 'media.trash_delete';
    public const string ACTION_MEDIA_TRASH_EMPTY = 'media.trash_empty';
    public const string ACTION_MEDIA_BULK_MOVE = 'media.bulk_move';
    public const string ACTION_MEDIA_RENAME = 'media.rename';
    public const string ACTION_MEDIA_MOVE = 'media.move';
    public const string ACTION_MEDIA_SUMMARY_REFRESH = 'media.summary_refresh';
    public const string ACTION_FOLDER_CREATE = 'folder.create';
    public const string ACTION_FOLDER_DELETE = 'folder.delete';
    public const string ACTION_FOLDER_RENAME = 'folder.rename';
    public const string ACTION_FOLDER_MOVE = 'folder.move';
    public const string ACTION_REDIRECT_CREATE = 'redirect.create';
    public const string ACTION_REDIRECT_UPDATE = 'redirect.update';
    public const string ACTION_REDIRECT_DELETE = 'redirect.delete';
    public const string ACTION_NOT_FOUND_DELETE = 'not_found.delete';
    public const string ACTION_NOT_FOUND_CLEAR = 'not_found.clear';
    public const string ACTION_REVISION_RESTORE = 'revision.restore';
    public const string ACTION_SETTINGS_UPDATE = 'settings.update';
    public const string ACTION_SYSTEM_CLEAR_CACHE = 'system.clear_cache';

    /** @var array<string, string> */
    private const array ACTION_LABELS = [
        self::ACTION_AUTH_LOGIN => 'Вход в админку',
        self::ACTION_AUTH_LOGOUT => 'Выход из админки',
        self::ACTION_PROFILE_UPDATE => 'Обновление профиля',
        self::ACTION_USER_CREATE => 'Создание пользователя',
        self::ACTION_USER_UPDATE => 'Обновление пользователя',
        self::ACTION_USER_DELETE => 'Удаление пользователя',
        self::ACTION_ARTICLE_CREATE => 'Создание статьи',
        self::ACTION_ARTICLE_UPDATE => 'Обновление статьи',
        self::ACTION_ARTICLE_PUBLISH => 'Публикация статьи',
        self::ACTION_ARTICLE_UNPUBLISH => 'Снятие статьи с публикации',
        self::ACTION_ARTICLE_TRASH => 'Перемещение статьи в корзину',
        self::ACTION_ARTICLE_RESTORE => 'Восстановление статьи',
        self::ACTION_ARTICLE_FORCE_DELETE => 'Окончательное удаление статьи',
        self::ACTION_ARTICLE_REPLACE_CATEGORIES => 'Замена категорий статьи',
        self::ACTION_ARTICLE_BULK => 'Массовое действие со статьями',
        self::ACTION_BOOK_CREATE => 'Создание книги',
        self::ACTION_BOOK_UPDATE => 'Обновление книги',
        self::ACTION_BOOK_PUBLISH => 'Публикация книги',
        self::ACTION_BOOK_UNPUBLISH => 'Снятие книги с публикации',
        self::ACTION_BOOK_TRASH => 'Перемещение книги в корзину',
        self::ACTION_BOOK_RESTORE => 'Восстановление книги',
        self::ACTION_BOOK_FORCE_DELETE => 'Окончательное удаление книги',
        self::ACTION_BOOK_BULK => 'Массовое действие с книгами',
        self::ACTION_CHAPTER_CREATE => 'Создание главы',
        self::ACTION_CHAPTER_UPDATE => 'Обновление главы',
        self::ACTION_CHAPTER_TRASH => 'Перемещение главы в корзину',
        self::ACTION_CHAPTER_RESTORE => 'Восстановление главы',
        self::ACTION_CHAPTER_FORCE_DELETE => 'Окончательное удаление главы',
        self::ACTION_PAGE_CREATE => 'Создание страницы',
        self::ACTION_PAGE_UPDATE => 'Обновление страницы',
        self::ACTION_PAGE_TRASH => 'Перемещение страницы в корзину',
        self::ACTION_PAGE_RESTORE => 'Восстановление страницы',
        self::ACTION_PAGE_FORCE_DELETE => 'Окончательное удаление страницы',
        self::ACTION_CATEGORY_CREATE => 'Создание категории',
        self::ACTION_CATEGORY_UPDATE => 'Обновление категории',
        self::ACTION_CATEGORY_DELETE => 'Удаление категории',
        self::ACTION_TAG_CREATE => 'Создание тега',
        self::ACTION_TAG_UPDATE => 'Обновление тега',
        self::ACTION_TAG_DELETE => 'Удаление тега',
        self::ACTION_MEDIA_UPLOAD => 'Загрузка файла',
        self::ACTION_MEDIA_METADATA => 'Сохранение метаданных файла',
        self::ACTION_MEDIA_TRASH => 'Перемещение файла в корзину',
        self::ACTION_MEDIA_BULK_TRASH => 'Массовое удаление файлов',
        self::ACTION_MEDIA_RESTORE => 'Восстановление файла',
        self::ACTION_MEDIA_TRASH_DELETE => 'Окончательное удаление файла',
        self::ACTION_MEDIA_TRASH_EMPTY => 'Очистка корзины медиатеки',
        self::ACTION_MEDIA_BULK_MOVE => 'Массовое перемещение файлов',
        self::ACTION_MEDIA_RENAME => 'Переименование файла',
        self::ACTION_MEDIA_MOVE => 'Перемещение файла',
        self::ACTION_MEDIA_SUMMARY_REFRESH => 'Обновление сводки медиатеки',
        self::ACTION_FOLDER_CREATE => 'Создание папки',
        self::ACTION_FOLDER_DELETE => 'Удаление папки',
        self::ACTION_FOLDER_RENAME => 'Переименование папки',
        self::ACTION_FOLDER_MOVE => 'Перемещение папки',
        self::ACTION_REDIRECT_CREATE => 'Создание редиректа',
        self::ACTION_REDIRECT_UPDATE => 'Обновление редиректа',
        self::ACTION_REDIRECT_DELETE => 'Удаление редиректа',
        self::ACTION_NOT_FOUND_DELETE => 'Удаление записи журнала 404',
        self::ACTION_NOT_FOUND_CLEAR => 'Очистка журнала 404',
        self::ACTION_REVISION_RESTORE => 'Восстановление версии материала',
        self::ACTION_SETTINGS_UPDATE => 'Сохранение настроек сайта',
        self::ACTION_SYSTEM_CLEAR_CACHE => 'Очистка кэша Twig',
    ];

    /** @var array<string, string> */
    private const array ENTITY_LABELS = [
        'user' => 'Пользователь',
        'article' => 'Статья',
        'book' => 'Книга',
        'chapter' => 'Глава',
        'page' => 'Страница',
        'category' => 'Категория',
        'tag' => 'Тег',
        'media' => 'Файл',
        'folder' => 'Папка',
        'redirect' => 'Редирект',
        'not_found' => 'Журнал 404',
        'revision' => 'Версия',
        'settings' => 'Настройки',
        'system' => 'Система',
        'auth' => 'Авторизация',
        'profile' => 'Профиль',
    ];

    private const int MAX_LABEL_LENGTH = 255;

    public function __construct(
        private readonly AdminActionRepository $repository,
        private readonly ?Logger $logger = null,
    ) {}

    public function record(
        User $actor,
        string $action,
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $label = null,
    ): ?AdminAction {
        $action = trim($action);

        if ($action === '') {
            return null;
        }

        try {
            $entry = new AdminAction();
            $entry->user_id = (int) $actor->id;
            $entry->user_name = (string) $actor->name;
            $entry->user_email = (string) $actor->email;
            $entry->action = mb_substr($action, 0, 100);
            $entry->entity_type = $entityType !== null && trim($entityType) !== ''
                ? mb_substr(trim($entityType), 0, 50)
                : null;
            $entry->entity_id = $entityId;
            $entry->label = $this->normalizeLabel($label);
            $entry->ip_address = RequestContext::clientIp();
            $this->repository->save($entry);

            return $entry;
        } catch (Throwable $exception) {
            $this->logger?->exception($exception, 'Не удалось записать действие администратора в журнал');

            return null;
        }
    }

    public function paginate(
        int $page = 1,
        int $perPage = 30,
        ?string $actionFilter = null,
        ?AuditLogFilter $filter = null,
    ): Page {
        return $this->repository->paginate($page, $perPage, $actionFilter, $filter);
    }

    /**
     * @return Collection<int, AdminAction>
     */
    public function export(?AuditLogFilter $filter = null): Collection
    {
        return $this->repository->findForExport($filter);
    }

    /**
     * @return Collection<int, AdminAction>
     */
    public function recent(int $limit = 8, ?int $userId = null): Collection
    {
        return $this->repository->findRecent($limit, $userId);
    }

    public function countOlderThan(Carbon $cutoff): int
    {
        return $this->repository->countOlderThan($cutoff);
    }

    public function deleteOlderThan(Carbon $cutoff): int
    {
        return $this->repository->deleteOlderThan($cutoff);
    }

    public static function describe(string $action): string
    {
        return self::ACTION_LABELS[$action] ?? $action;
    }

    public static function describeEntity(?string $entityType): string
    {
        if ($entityType === null || $entityType === '') {
            return '';
        }

        return self::ENTITY_LABELS[$entityType] ?? $entityType;
    }

    /**
     * @return list<string>
     */
    public static function actionKeys(): array
    {
        return array_keys(self::ACTION_LABELS);
    }

    /**
     * @return list<string>
     */
    public static function entityKeys(): array
    {
        return array_keys(self::ENTITY_LABELS);
    }

    private function normalizeLabel(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }

        $clean = trim(strip_tags($label));
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);

        if ($clean === '') {
            return null;
        }

        if (mb_strlen($clean) > self::MAX_LABEL_LENGTH) {
            return mb_substr($clean, 0, self::MAX_LABEL_LENGTH - 1) . '…';
        }

        return $clean;
    }
}
