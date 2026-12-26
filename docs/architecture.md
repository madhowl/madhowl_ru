# Архитектура

## Обзор слоёв

Приложение разделено на слои. Зависимости направлены сверху вниз: контроллер знает о сервисах, репозиториях и слое
представлений, сервис — о репозитории и моделях, репозиторий — о модели Eloquent. Модель знает только о БД.

```
Controller ──▶ Service ──▶ Repository ──▶ Eloquent Model ──▶ Database
     │                           │
     ├──▶ PaginationPresenter ───┴──▶ Page DTO
     └──▶ FrontView (Twig)
```

| Слой       | Каталог                  | Ответственность                                                                                                 |
|------------|--------------------------|-----------------------------------------------------------------------------------------------------------------|
| Controller | `src/Controllers`        | Приём PSR-7 запроса, извлечение параметров, координация сервисов/репозиториев, формирование `ResponseInterface` |
| Middleware | `src/Http/Middleware`    | CSRF-проверка, защита `/admin` авторизацией и ограничение admin-only разделов ролью `admin`                     |
| Service    | `src/Services`           | Бизнес-правила, авторизация, авторы/роли и профиль, журнал действий, иерархия категорий, загрузка обложек, медиатека и учёт просмотров |
| Repository | `src/Repositories`       | Запросы к БД через Eloquent, сборка моделей, коллекций и `Page` DTO                                             |
| Filter     | `src/Filters`            | Типизированные DTO фильтров списков админки: разбор query-параметров, белые списки сортировки и сборка URL     |
| Model      | `src/Models`             | Eloquent-модели, отношения, casts, query scopes, вычисляемые аксессоры                                          |
| View       | `src/Views`, `templates` | Рендеринг Twig-шаблонов в HTML/XML-строку                                                                       |
| Core       | `src/Core`               | Инфраструктура: БД, схема, сессия, CSRF, flash-сообщения, заголовки безопасности, throttling, логирование, EXIF-ориентация, пагинация |
| Security   | `src/Security`           | Политики безопасности: безопасные редиректы и требования к паролям                                        |
| Install    | `src/Install`            | Мастер установки: окружение, `.env`, БД, администратор, демо-контент, lock-файл                            |

## Схема зависимостей

```mermaid
graph TD
    IDX[public/index.php] --> R[league/route Router]
    R --> MW[Auth / Csrf middleware]
    MW --> C[Controller]
    C --> S[Services]
    S --> SEO[SeoService]
    C --> AR[ArticleRepository]
    C --> BR[BookRepository]
    C --> BCR[BookChapterRepository]
    C --> SRCH[SearchRepository]
    C --> SYS[SystemStatusService]
    SYS --> SYSR[SystemStatusRepository]
    SYS --> TSS[TaskStatusService]
    C --> CR[CategoryRepository]
    C --> PR[PageRepository]
    C --> TR[TagRepository]
    C --> V[FrontView / Twig]
    S --> BS[BookService]
    S --> BCS[BookCoverService]
    C --> BCS
    S --> CR
    S --> SR[SettingsService]
    SR --> STR[SettingsRepository]
    SR --> PR
    SR --> CFG[config/site.php fallback]
    S --> UR[UserRepository]
    S --> CI[CoverImageService]
    S --> MM[MediaManagerService]
    S --> MT[MediaTrashService]
    S --> MD[MediaMetadataService]
    S --> MR[MediaReferenceService]
    S --> CS[ContentSanitizer]
    S --> LT[LoginThrottle]
    S --> VS[ViewService]
    VS --> VR[ViewRepository]
    VR --> M
    MM --> CI
    MM --> IO[ImageOptimizationService]
    MM --> MT
    MM --> MD
    CI --> IO
    BCS --> IO
    MR --> AR
    MR --> BR
    BS --> BR
    BS --> BCR
    AR --> M[Eloquent Models]
    BR --> M
    BCR --> M
    SRCH --> M
    CR --> M
    TR --> M
    UR --> M
    AR --> P[Page DTO]
    M --> DB[(MySQL / SQLite)]
    C --> PP[PaginationPresenter]
    PP --> P
```

## Поток запроса

1. Точка входа (`public/index.php`) проверяет путь `/install` и до подключения `src/bootstrap.php` передаёт
   управление `install/install.php`. Поэтому мастер работает на сайте без `.env` и без таблиц.
2. `src/bootstrap.php`:
    - загружает `.env` и `config/site.php`;
    - создаёт `league/container` и инициализирует Capsule через `Database::boot()`;
    - запускает сессию для web-запросов, регистрирует `Session`, `Csrf`, `Flash`, `AuthService`;
    - регистрирует репозитории, сервисы, middleware, контроллеры и Twig;
    - настраивает Twig-глобалы (`site`, `nav`, `socials`, `contacts`, `footer_pages`, `current_user`,
      `csrf_token`, `flash`, `rss_url` и др.); значения `site`, `socials`, `contacts` и `footer_pages` берутся из
      `SettingsService` (БД с фолбэком на `config/site.php`);
    - регистрирует маршруты и middleware в `league/route`.
3. `public/index.php` создаёт PSR-7 `ServerRequestInterface` и вызывает `$router->dispatch($request)`.
4. Глобальный `CsrfMiddleware` проверяет `_token` у `POST`, `PUT`, `PATCH`, `DELETE`; для AJAX допускается заголовок
   `X-CSRF-Token`.
5. Для группы `/admin` дополнительно работает `AuthMiddleware`; неавторизованный запрос перенаправляется на
   `/login?redirect=...`. Для admin-only маршрутов (`/admin/users*`, `/admin/settings*`, `/admin/system*`,
   `/admin/redirects*`, `/admin/audit*`) дополнительно подключён `AdminOnlyMiddleware`: при роли `editor` выбрасывается
   `ForbiddenException` (`403`). Для статей, книг, глав и их ревизий `AbstractAdminController::requireContentAccess()`
   проверяет владельца материала (`author_id`, для главы — автор книги): администратор имеет доступ ко всем, редактор —
   только к своим; массовые действия пропускают чужие элементы с flash-ошибкой.
6. Контроллер обращается к сервису/репозиторию; при отсутствии сущности выбрасывает
   `League\Route\Http\Exception\NotFoundException`.
7. Контроллер передаёт данные во `FrontView`, получает строку и оборачивает её в
   `Laminas\Diactoros\Response` через `responseWrapper()`. JSON-эндпоинты (медиатека) используют `json()`.
8. `public/index.php` обрабатывает `HttpExceptionInterface` (404 — отдельная страница, остальные — `pages/error.html.twig`)
   и `Throwable` (500 с записью в `App\Core\Logger`; в `APP_DEBUG=true` исключение уходит в Whoops без записи).
   HTTP-ошибки со статусом 500+ и необработанные исключения пишутся в `storage/logs/app-YYYY-MM-DD.log`.
   Для JSON-эндпоинтов `/admin/media/*` ошибки возвращаются в JSON. Для 404 вне медиатеки `GET`/`HEAD` сначала
   ищется активное правило в `RedirectService` (ответ `301`/`302`/`308` с `Location` и инкрементом `hits`), иначе
   запрос агрегируется в `NotFoundLogService`; ошибки этих шагов логируются `Logger`, но страница 404 отдаётся.
9. Ко всем ответам добавляются заголовки `Content-Security-Policy` (с nonce), `X-Content-Type-Options`,
   `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy` и, при HTTPS, `Strict-Transport-Security`.
10. `SapiEmitter` отправляет ответ клиенту.

## Таблица маршрутов

Маршруты регистрируются в `src/bootstrap.php`:

| Метод | Шаблон URI                        | Контроллер и метод                    | Назначение                                                     |
|-------|-----------------------------------|---------------------------------------|----------------------------------------------------------------|
| `GET` | `/`                               | `HomeController::index`               | Главная: hero, свежие статьи, рубрики, автор и теги            |
| `GET` | `/coming-soon`                    | `HomeController::comingSoon`          | Страница-заглушка                                              |
| `GET` | `/blog`                           | `BlogController::index`               | Список опубликованных статей с пагинацией                      |
| `GET` | `/books`                          | `BookController::index`               | Каталог опубликованных книг и учебников (фильтр `?type=`)      |
| `GET` | `/books/{bookSlug}/chapters/{chapterSlug}` | `BookController::chapter`     | Глава книги                                                    |
| `GET` | `/books/{slug}`                   | `BookController::show`                | Карточка опубликованной книги                                  |
| `GET` | `/search`                         | `SearchController::index`             | Поиск по опубликованным статьям, книгам и главам (`SearchRepository`) |
| `GET` | `/sitemap.xml`                    | `SitemapController::sitemap`          | XML-карта сайта: статьи, книги и главы, категории, теги и статические страницы |
| `GET` | `/robots.txt`                     | `SitemapController::robots`           | Правила обхода и ссылка на карту сайта                         |
| `GET` | `/pages/{slug}`                   | `PageController::show`                | Статическая страница по безопасному slug                       |
| `GET` | `/post/{slug}`                    | `PostController::show`                | Детальная страница статьи                                      |
| `GET` | `/tags/{slug}`                    | `TagController::show`                 | Статьи по тегу                                                 |
| `GET` | `/tag/{slug}`                     | `TagController::legacyRedirect`       | 301-редирект на `/tags/{slug}`                                 |
| `GET` | `/categories/{path}`              | `CategoryController::show`            | Категория и её поддерево                                       |
| `GET` | `/rss`                            | `RssController::page`                 | HTML-страница RSS (статьи, книги, главы)                       |
| `GET` | `/rss.xml`                        | `RssController::show`                 | RSS 2.0 XML (статьи, книги, главы)                             |
| `GET` | `/login`                          | `AuthController::showLogin`           | Форма входа                                                    |
| `POST`| `/login`                          | `AuthController::login`               | Проверка пароля и создание сессии                              |
| `POST`| `/admin/logout`                   | `AuthController::logout`              | Выход                                                          |
| `GET` | `/admin/profile`                  | `Admin\ProfileController::edit`       | Профиль текущего пользователя                                  |
| `POST`| `/admin/profile`                  | `Admin\ProfileController::update`     | Сохранение профиля и/или смена пароля                          |
| `GET` | `/admin/users`                    | `Admin\UserController::index`         | Список авторов с количеством материалов                        |
| `GET` | `/admin/users/create`             | `Admin\UserController::create`        | Форма нового автора                                            |
| `POST`| `/admin/users`                    | `Admin\UserController::store`         | Создание автора                                                |
| `GET` | `/admin/users/{id}/edit`          | `Admin\UserController::edit`          | Редактирование автора                                          |
| `POST`| `/admin/users/{id}`               | `Admin\UserController::update`        | Обновление автора                                              |
| `POST`| `/admin/users/{id}/delete`        | `Admin\UserController::destroy`       | Удаление автора с проверкой защит                              |
| `GET` | `/dashboard`                      | `HomeController::dashboardRedirect`   | 301-редирект на `/admin`                                       |
| `GET` | `/admin`                          | `Admin\DashboardController::index`    | Дашборд                                                        |
| `GET` | `/admin/search?q=`                | `Admin\GlobalSearchController::index` | Глобальный поиск по материалам админки, включая корзину         |
| `GET` | `/admin/system`                   | `Admin\SystemController::index`        | Системный статус: PHP, БД, файлы, права, cron-маркеры, последние ошибки журнала и кэш Twig |
| `POST`| `/admin/system/clear-cache`       | `Admin\SystemController::clearTwigCache` | Очистка `storage/cache/twig` с проверкой CSRF                  |
| `GET` | `/admin/audit`                    | `Admin\AuditController::index`        | Журнал действий (только `admin`, фильтры, пагинация)            |
| `GET` | `/admin/audit/export`             | `Admin\AuditController::export`       | CSV-экспорт журнала действий (только `admin`, до 10 000 записей) |
| `GET` | `/admin/redirects`                | `Admin\RedirectController::index`      | Правила редиректов и вкладка журнала 404 (`?tab=404`)           |
| `GET` | `/admin/redirects/create`         | `Admin\RedirectController::create`     | Форма нового редиректа (с `?source_path=`)                      |
| `POST`| `/admin/redirects`                | `Admin\RedirectController::store`      | Создание редиректа                                              |
| `POST`| `/admin/redirects/not-found/clear` | `Admin\RedirectController::clearNotFound` | Очистка журнала 404                                       |
| `POST`| `/admin/redirects/not-found/{id}/delete` | `Admin\RedirectController::destroyNotFound` | Удаление записи журнала 404                         |
| `GET` | `/admin/redirects/{id}/edit`       | `Admin\RedirectController::edit`       | Редактирование редиректа                                       |
| `POST`| `/admin/redirects/{id}`            | `Admin\RedirectController::update`     | Обновление редиректа                                            |
| `POST`| `/admin/redirects/{id}/delete`     | `Admin\RedirectController::destroy`    | Удаление редиректа                                              |
| `GET` | `/admin/articles`                 | `Admin\ArticleController::index`      | Список статей с поиском и фильтрами                            |
| `GET` | `/admin/articles/create`          | `Admin\ArticleController::create`     | Форма новой статьи                                             |
| `POST`| `/admin/articles`                 | `Admin\ArticleController::store`      | Создание статьи                                                |
| `POST`| `/admin/articles/bulk`            | `Admin\ArticleController::bulk`       | Массовые действия над статьями и замена категорий              |
| `GET` | `/admin/articles/{id}/edit`       | `Admin\ArticleController::edit`       | Редактирование статьи                                          |
| `GET` | `/admin/articles/{id}/preview`    | `Admin\ArticleController::preview`    | Предпросмотр статьи любого статуса (только для админки)        |
| `POST`| `/admin/articles/{id}`            | `Admin\ArticleController::update`     | Обновление статьи                                              |
| `POST`| `/admin/articles/{id}/publish`    | `Admin\ArticleController::publish`    | Публикация статьи сейчас                                       |
| `POST`| `/admin/articles/{id}/unpublish`  | `Admin\ArticleController::unpublish`  | Перевод статьи в черновик                                      |
| `POST`| `/admin/articles/{id}/delete`     | `Admin\ArticleController::destroy`    | Мягкое удаление статьи в корзину                               |
| `POST`| `/admin/articles/{id}/restore`    | `Admin\ArticleController::restore`    | Восстановление статьи из корзины                               |
| `POST`| `/admin/articles/{id}/force-delete` | `Admin\ArticleController::forceDelete` | Окончательное удаление статьи и её статистики просмотров    |
| `GET` | `/admin/books`                    | `Admin\BookController::index`         | Список книг: поиск, фильтры и корзина                          |
| `GET` | `/admin/books/create`             | `Admin\BookController::create`        | Форма новой книги                                              |
| `POST`| `/admin/books`                    | `Admin\BookController::store`         | Создание книги                                                 |
| `POST`| `/admin/books/bulk`               | `Admin\BookController::bulk`          | Массовые действия над книгами                                  |
| `GET` | `/admin/books/{id}/edit`          | `Admin\BookController::edit`          | Редактирование книги                                           |
| `GET` | `/admin/books/{id}/preview`       | `Admin\BookController::preview`       | Предпросмотр книги в публичном шаблоне (только для админки)    |
| `POST`| `/admin/books/{id}`               | `Admin\BookController::update`        | Обновление книги                                               |
| `POST`| `/admin/books/{id}/publish`       | `Admin\BookController::publish`       | Публикация книги (нужны главы; безопасный `redirect`)          |
| `POST`| `/admin/books/{id}/unpublish`     | `Admin\BookController::unpublish`     | Снятие книги с публикации                                      |
| `POST`| `/admin/books/{id}/delete`        | `Admin\BookController::destroy`       | Мягкое удаление книги и глав                                   |
| `POST`| `/admin/books/{id}/restore`       | `Admin\BookController::restore`       | Восстановление книги и глав                                    |
| `POST`| `/admin/books/{id}/force-delete`  | `Admin\BookController::forceDelete`   | Окончательное удаление книги и глав                            |
| `GET` | `/admin/books/{bookId}/chapters`  | `Admin\BookChapterController::index`  | Главы книги и корзина глав                                     |
| `GET` | `/admin/books/{bookId}/chapters/create` | `Admin\BookChapterController::create` | Форма новой главы                                         |
| `POST`| `/admin/books/{bookId}/chapters`  | `Admin\BookChapterController::store`  | Создание главы                                                 |
| `GET` | `/admin/books/{bookId}/chapters/{id}/edit` | `Admin\BookChapterController::edit` | Редактирование главы                                    |
| `GET` | `/admin/books/{bookId}/chapters/{id}/preview` | `Admin\BookChapterController::preview` | Предпросмотр главы в публичном шаблоне (только для админки) |
| `POST`| `/admin/books/{bookId}/chapters/{id}` | `Admin\BookChapterController::update` | Обновление главы                                          |
| `POST`| `/admin/books/{bookId}/chapters/{id}/delete` | `Admin\BookChapterController::destroy` | Мягкое удаление главы                                 |
| `POST`| `/admin/books/{bookId}/chapters/{id}/restore` | `Admin\BookChapterController::restore` | Восстановление главы                                   |
| `POST`| `/admin/books/{bookId}/chapters/{id}/force-delete` | `Admin\BookChapterController::forceDelete` | Окончательное удаление главы                     |
| `GET` | `/admin/revisions/{type}/{id}`    | `Admin\RevisionController::index`     | История версий материала (`article|book|chapter|page`)         |
| `GET` | `/admin/revisions/{type}/{id}/{revisionId}` | `Admin\RevisionController::show` | Просмотр снимка версии                              |
| `POST`| `/admin/revisions/{type}/{id}/{revisionId}/restore` | `Admin\RevisionController::restore` | Восстановление версии с созданием новой записи |
| `GET` | `/admin/media`                    | `Admin\MediaController::index`        | Страница медиатеки                                             |
| `POST`| `/admin/media/summary/refresh`    | `Admin\MediaController::refreshSummary` | Сброс кэша сводки медиатеки (CSRF) и редирект на `/admin#media-library` |
| `GET` | `/admin/media/items`              | `Admin\MediaController::items`        | JSON-список файлов и папок: `scope`, `path`, `q`, `sort`, `dir`, `page`, `per_page`, `unused` |
| `GET` | `/admin/media/folders`            | `Admin\MediaController::folders`      | JSON-дерево папок для перемещения                              |
| `POST`| `/admin/media/upload`             | `Admin\MediaController::upload`       | JSON-загрузка изображения в текущую папку                      |
| `POST`| `/admin/media/metadata`           | `Admin\MediaController::updateMetadata` | JSON-сохранение alt-текста и подписи файла                   |
| `POST`| `/admin/media/delete`             | `Admin\MediaController::deleteFile`   | JSON-перенос файла в корзину с проверкой ссылок                 |
| `POST`| `/admin/media/bulk/delete`        | `Admin\MediaController::bulkDelete`   | Массовый перенос в корзину (до 100, отчёт `{deleted, skipped, failed}`) |
| `POST`| `/admin/media/bulk/move`          | `Admin\MediaController::bulkMove`     | Массовое перемещение (до 50, отчёт `{moved, skipped, failed}`)  |
| `GET` | `/admin/media/trash`              | `Admin\MediaController::trash`        | JSON-список файлов в корзине                                   |
| `GET` | `/admin/media/trash/thumbnail`    | `Admin\MediaController::trashThumbnail` | WebP-превью файла из корзины                                |
| `POST`| `/admin/media/trash/restore`      | `Admin\MediaController::restoreTrash` | Восстановление файла из корзины                                |
| `POST`| `/admin/media/trash/delete`       | `Admin\MediaController::deleteTrash`  | Безвозвратное удаление файла из корзины                        |
| `POST`| `/admin/media/trash/empty`        | `Admin\MediaController::emptyTrash`   | Полная очистка корзины                                         |
| `POST`| `/admin/media/rename`             | `Admin\MediaController::renameFile`   | Переименование файла и перезапись ссылок                       |
| `POST`| `/admin/media/move`               | `Admin\MediaController::moveFile`     | Перемещение файла и перезапись ссылок                          |
| `POST`| `/admin/media/folders`            | `Admin\MediaController::createFolder` | Создание папки                                                 |
| `POST`| `/admin/media/folders/delete`     | `Admin\MediaController::deleteFolder` | Удаление пустой папки                                          |
| `POST`| `/admin/media/folders/rename`     | `Admin\MediaController::renameFolder` | Переименование папки и перезапись ссылок                       |
| `POST`| `/admin/media/folders/move`       | `Admin\MediaController::moveFolder`   | Перемещение папки и перезапись ссылок                          |
| `GET` | `/admin/categories`               | `Admin\CategoryController::index`     | Список категорий                                               |
| `GET` | `/admin/categories/create`        | `Admin\CategoryController::create`    | Форма новой категории                                          |
| `POST`| `/admin/categories`               | `Admin\CategoryController::store`     | Создание категории                                             |
| `GET` | `/admin/categories/{id}/edit`     | `Admin\CategoryController::edit`      | Редактирование категории                                       |
| `POST`| `/admin/categories/{id}`          | `Admin\CategoryController::update`    | Обновление категории                                           |
| `POST`| `/admin/categories/{id}/delete`   | `Admin\CategoryController::destroy`   | Удаление категории                                             |
| `GET` | `/admin/tags`                     | `Admin\TagController::index`          | Список тегов                                                   |
| `GET` | `/admin/tags/create`              | `Admin\TagController::create`         | Форма нового тега                                              |
| `POST`| `/admin/tags`                     | `Admin\TagController::store`          | Создание тега                                                  |
| `GET` | `/admin/tags/{id}/edit`           | `Admin\TagController::edit`           | Редактирование тега                                            |
| `POST`| `/admin/tags/{id}`                | `Admin\TagController::update`         | Обновление тега                                                |
| `POST`| `/admin/tags/{id}/delete`         | `Admin\TagController::destroy`        | Удаление тега                                                  |
| `GET` | `/admin/pages`                    | `Admin\PageController::index`         | Список статических страниц и корзина `?trashed=1`               |
| `GET` | `/admin/pages/create`             | `Admin\PageController::create`        | Форма новой страницы                                           |
| `POST`| `/admin/pages`                    | `Admin\PageController::store`         | Создание страницы                                              |
| `GET` | `/admin/pages/{id}/edit`          | `Admin\PageController::edit`          | Редактирование страницы                                        |
| `POST`| `/admin/pages/{id}`               | `Admin\PageController::update`        | Обновление страницы                                            |
| `POST`| `/admin/pages/{id}/delete`        | `Admin\PageController::destroy`       | Мягкое удаление страницы в корзину                             |
| `POST`| `/admin/pages/{id}/restore`       | `Admin\PageController::restore`       | Восстановление страницы из корзины                             |
| `POST`| `/admin/pages/{id}/force-delete`  | `Admin\PageController::forceDelete`   | Окончательное удаление страницы                                |
| `GET` | `/admin/settings`                 | `Admin\SettingsController::edit`      | Форма настроек сайта (контакты, соцсети, пороги наблюдаемости) |
| `POST`| `/admin/settings`                 | `Admin\SettingsController::update`    | Сохранение настроек сайта                                      |

> Статичные маршруты (`/`, `/coming-soon`, `/blog`, `/books`, `/sitemap.xml`, `/robots.txt`, `/rss`,
> `/admin/articles/create`, `/admin/books/create`, `/admin/books/{bookId}/chapters/create`) регистрируются выше
> маршрутов с регулярными выражениями. Маршрут главы `/books/{bookSlug}/chapters/{chapterSlug}` объявлен выше
> `/books/{slug}`, чтобы slug книги не перехватывал главы.

Admin-only маршруты (`/admin/users*`, `/admin/settings*`, `/admin/system*`, `/admin/redirects*`, `/admin/audit*`)
зарегистрированы отдельной группой с `AuthMiddleware` и `AdminOnlyMiddleware`, сформированной после основной группы
`/admin`; порядок статичных маршрутов перед регулярными сохраняется. Пункты меню для редактора скрывает
`App\Core\AdminNavigation::filter()` на основе `config/site.php`.

Маршрута `/install` в таблице нет: `public/index.php` перехватывает его до сборки контейнера и подключает
`install/install.php`. Прямой доступ к файлам `install/` закрыт отдельным `.htaccess`.

## Установщик

- `RequirementsChecker` — PHP, расширения, `vendor/autoload.php` и права на каталоги.
- `InstallSession` — отдельная сессия `mvc_install`, CSRF-токен и состояние мастера.
- `KeyFile` — чтение `storage/install.key` и сравнение через `hash_equals()`.
- `DatabaseConfig` — валидация параметров MySQL/SQLite и преобразование в overrides для `Database::boot()`.
- `EnvWriter` — атомарная запись `.env`, резервная копия старого файла, права `600`.
- `DemoContent` — 3 категории, 3 тега и демонстрационная статья через Eloquent и `ContentSanitizer`.
- `Installer` — проверка БД, схема, администратор с ролью `admin` (`UserRole::Admin`), lock-файл `storage/installed.lock`.

Подробнее: [Установка](installation.md).

## Контейнер зависимостей

Регистрация выполняется в `src/bootstrap.php`, автозагрузка классов не используется:

```php
$session = new Session();
if (PHP_SAPI !== 'cli') {
    $session->start();
}

$container->addShared(Session::class, $session);
$container->addShared(Csrf::class, new Csrf($session));
$container->addShared(Flash::class, new Flash($session));

$container->addShared(AuthService::class)
    ->addArguments([Session::class, UserRepository::class, LoginThrottle::class]);

$container->add(LoginThrottle::class)
    ->addArgument($basePath . '/storage/cache/throttle');

$container->add(ContentSanitizer::class);

$container->add(CategoryService::class)
    ->addArgument(CategoryRepository::class);

$container->add(MediaThumbnailService::class)
    ->addArgument($basePath);

$container->add(ImageOptimizationService::class);

$container->add(CoverImageService::class)
    ->addArguments([$basePath, MediaThumbnailService::class, ImageOptimizationService::class]);

$container->add(MediaTrashService::class)
    ->addArguments([$basePath, MediaThumbnailService::class]);

$container->add(MediaMetadataService::class)
    ->addArgument($basePath);

$container->add(MediaManagerService::class)
    ->addArguments([
        $basePath,
        CoverImageService::class,
        MediaThumbnailService::class,
        MediaTrashService::class,
        MediaMetadataService::class,
        ImageOptimizationService::class,
    ]);

$container->add(BookService::class)
    ->addArguments([BookRepository::class, BookChapterRepository::class]);

$container->add(BookCoverService::class)
    ->addArguments([$basePath, MediaThumbnailService::class, ImageOptimizationService::class]);

$container->add(MediaReferenceService::class)
    ->addArguments([ArticleRepository::class, BookRepository::class]);

$container->add(MediaLibrarySummaryService::class)
    ->addArguments([
        MediaManagerService::class,
        MediaReferenceService::class,
        MediaTrashService::class,
        $basePath . '/storage/cache',
        MediaLibrarySummaryService::CACHE_TTL_SECONDS,
    ]);
```

Правила:

- `addShared` — для объектов с состоянием/подключением (Capsule, Connection, Session, AuthService, Twig).
- `add` — для stateless-сервисов, репозиториев и контроллеров.
- Зависимости передаются явно через `addArgument()` или `addArguments()`.
- Twig получает `cache` (`storage/cache/twig`), `debug`, `strict_variables` и `auto_reload` от `APP_DEBUG`.

## Системный статус и cron-маркеры

- `SystemStatusRepository` отдаёт драйвер, имя/размер БД (SQLite — файл и WAL; MySQL — `information_schema.tables`)
  без сырого SQL в сервисах и контроллерах.
- `SystemStatusService` собирает сведения о PHP, расширениях, БД, диске, медиатеке, резервных копиях, правах на
  запись, последних ошибках журнала, кэше Twig и статусах cron; очищает только содержимое `storage/cache/twig`.
- `TaskStatusService` атомарно пишет JSON-маркеры в `storage/cache/task-status/{task}.json` (статус, время
  старта/финиша, краткое сообщение). Каталог можно переопределить через `TASK_STATUS_DIR`.
- `MediaTrashCleanupTask` инкапсулирует очистку корзины медиатеки и запись маркера для
  `bin/cleanup-media-trash.php`; `AdminActionCleanupTask` удаляет старые записи `admin_actions` по сроку хранения
  (по умолчанию 90 дней) для `bin/cleanup-admin-actions.php`; `bin/backup.php` и `bin/system-check.php` пишут
  маркеры `backup.json` и `system-check.json` после успешного запуска или ошибки (ошибки также попадают в `Logger`).
- `SystemCheckHistoryService` хранит историю системных проверок в `storage/cache/system-checks/history.jsonl`
  (каталог переопределяется `SYSTEM_CHECK_HISTORY_DIR`): снимок из `SystemStatusService::overview()` содержит
  размер БД, свободное место и процент диска, возраст последнего бэкапа, число ошибок cron и проблемные задачи,
  проблемы прав и число отсутствующих обязательных расширений. Запись дозаписывает JSON-строку атомарно
  (`FILE_APPEND | LOCK_EX`), чтение пропускает повреждённые строки, `prune()` удаляет снимки старше
  `observability.history_retention_days` (90 дней) и сверх `history_max_records` (500); `history()` и `dynamics()`
  отдают последние снимки, текущий и предыдущий. `bin/system-check.php` поддерживает `--dry-run`, `--quiet`,
  `--help`; при ошибке пишет маркер `TaskStatusService::TASK_SYSTEM_CHECK` и запись в лог.
- `SystemHealthService` оценивает `overview()` по порогам из `SettingsService::observabilityThresholds()`:
  critical — ошибка cron (`error`), проблемы прав, нет обязательных расширений PHP, заполнение диска не ниже
  порога (по умолчанию 90%); warning — отсутствие или устаревание последнего бэкапа (по умолчанию старше 2 дней)
  и cron-задача со статусом `never`. Возвращает уровень, счётчики и список уведомлений с ключами, заголовком,
  сообщением и ссылкой на `/admin/system`; бэкап из веба не запускается.
- `AuditLogFilter` (`src/Filters`) разбирает `action`, `user`, `entity_type`, `date_from`, `date_to`, проверяет
  даты (`Y-m-d`) и переставляет перевёрнутый диапазон; `AdminActionRepository` применяет фильтры к ленте и экспорту
  и удаляет записи старше cutoff через Eloquent.
- `Admin\SystemController` рендерит `templates/pages/admin/system.html.twig`; POST-очистка кэша защищена
  `CsrfMiddleware`.

## Логирование

- `App\Core\Logger` зарегистрирован в контейнере как shared-сервис и пишет JSON-строки в
  `storage/logs/app-YYYY-MM-DD.log` (`LOG_DIR` переопределяет каталог, `LOG_RETENTION_DAYS` — срок хранения в
  днях, по умолчанию 14, допустимо 1–365). Старые дневные файлы удаляются при записи новой записи; чужие файлы
  и символические ссылки не затрагиваются.
- Перед записью сообщение и контекст очищаются от секретов: значений переменных окружения с именами
  `*_PASSWORD`, `*_SECRET`, `*_TOKEN`, `*_API_KEY`, `*_APP_KEY` и т. п., паролей/токенов в тексте, `Bearer`/`Basic`,
  userinfo в URL и JWT. Стек вызовов хранится без аргументов, размеры строк и глубина контекста ограничены.
- `LOG_DIR` и `LOG_RETENTION_DAYS` читаются из `.env` и в веб-запросах, и в CLI-скриптах (`bin/backup.php`,
  `bin/cleanup-media-trash.php`, `bin/cleanup-admin-actions.php`, `bin/system-check.php`).
- `public/index.php` логирует исключения со статусом 500+ и необработанные `Throwable`, а также ошибки обработки
  редиректа и записи в журнал 404 (при этом 404 продолжает отдаваться); `ViewService` — ошибки учёта просмотров;
  `bin/backup.php`, `MediaTrashCleanupTask`, `AdminActionCleanupTask` и `bin/system-check.php` — сбои CLI-задач.
  В `APP_DEBUG=true` Whoops получает исключение без записи в файл.
- `SystemStatusService::logs()` отдаёт каталог, срок хранения, число файлов, объём и последние 20 ошибок для
  блока «Журнал ошибок» на `/admin/system`.

## Каталог `src/Core`

- `Database.php` — инициализация Eloquent Capsule для MySQL и SQLite, разрешение пути SQLite и pragmas.
- `Schema.php` — переносимая схема таблиц для MySQL/SQLite через `Illuminate\Database\Schema\Blueprint`;
  идемпотентно добавляет `deleted_at` существующим таблицам `articles` и `pages`, таблицы `content_revisions`,
  `redirects` и `not_found_logs`.
- `Session.php` — старт сессии, cookie `HttpOnly`, `SameSite=Lax`, `Secure` при HTTPS или по `SESSION_SECURE`,
  регенерация и уничтожение.
- `RequestContext.php` — единое определение HTTPS и IP клиента, доверие `X-Forwarded-*` только при `TRUST_PROXY=1`.
- `SecurityHeaders.php` — nonce для CSP и набор заголовков безопасности, HSTS при HTTPS.
- `LoginThrottle.php` — файловые счётчики неудачных входов (email+IP и IP) с блокировкой и `Retry-After`.
- `Csrf.php` — токен в сессии и сравнение через `hash_equals()`.
- `Flash.php` — одноразовые сообщения для шаблонов.
- `Logger.php` — файловый JSON-логгер `storage/logs/app-YYYY-MM-DD.log` с маскированием секретов, ротацией по
  `LOG_RETENTION_DAYS` и чтением последних ошибок для админки.
- `PathNormalizer.php` — нормализация пути запроса (слеши, управляющие символы) и распознавание статики для
  правил редиректов и журнала 404.
- `ImageOrientation.php` — отображение EXIF-ориентаций 1–8 на поворот/отражение GD-изображения.
- `Pagination/Page.php` — неизменяемый DTO результата выборки.
- `Pagination/PaginationPresenter.php` — преобразует `Page` в массив для `partials/pagination.html.twig`.

## Middleware

- `App\Http\Middleware\CsrfMiddleware` — проверяет `_token` у небезопасных методов, при ошибке выбрасывает
  `ForbiddenException` (403).
- `App\Http\Middleware\AuthMiddleware` — пропускает авторизованного пользователя, иначе 302 на
  `/login?redirect=<текущий URL>`.

## Каталог `src/Services`

- `CategoryService` — иерархия категорий: проверка циклов, пути/URL, дерево, плоский список для select,
  плоский список с URL для карты сайта, общее количество категорий, кэш `findAll()` на время запроса,
  удаление и инвалидация кэша.
- `SeoService` — canonical и абсолютные URL, Open Graph/Twitter-метаданные, JSON-LD (`WebSite`,
  `BreadcrumbList`, `Article`, `Book`, `Chapter`) и адреса изображений с учётом `assets_base`/CDN; берёт
  название/описание/автора из `SettingsService` (или массива конфигурации в тестах). Для книг и глав есть
  `forBook()` и `forBookChapter()`.
- `SettingsService` — настройки сайта (`site_name`, `site_author`, `site_description`, `contact_email`,
  `contact_text`, `socials` JSON, пороги наблюдаемости `observability_backup_max_age_days` и
  `observability_disk_used_percent`): чтение из БД с фолбэком на `config/site.php` (секция `observability`) при
  пустых значениях, некорректных числах или отсутствующей таблице, кэш на время запроса, валидация JSON-списка
  соцсетей (`label`, `url`, `icon`), `observabilityThresholds()`/`backupMaxAgeDays()`/`diskUsedPercent()`, список
  страниц для футера из `PageRepository`.
- `AuthService` — `attempt()`, `login()`, `logout()`, `user()`, `check()`, `isLocked()`, `retryAfter()`;
  `password_verify()`, `password_needs_rehash()` и интеграция с `LoginThrottle`.
- `ContentSanitizer` — allowlist-очистка HTML статей, статических страниц и глав книг перед сохранением
  (`symfony/html-sanitizer`).
- `ContentRevisionService` — снимки текстовых полей статей, книг, глав и страниц в `content_revisions` при
  сохранении (без дублей при неизменных полях), история и просмотр версий, восстановление с созданием новой
  версии, проверка наличия файла обложки и подбор уникального `slug`, очистка версий при окончательном удалении
  (для книги — вместе с главами).
- `ImageOptimizationService` — кодирование GD с подбором качества под лимит веса: JPEG/WebP 85 → 40, PNG
  compression level 9 и перекодирование крупного PNG в WebP с сохранением прозрачности; лимиты 512 КБ для
  обложек и 1 МБ для изображений статей.
- `CoverImageService` — валидация размера/пикселей (включая фактический размер содержимого) и перекодирование
  обложки статьи в JPEG 1360×480 через `ImageOptimizationService`, сохранение в подкаталог, удаление старого
  файла вместе с превью.
- `BookCoverService` — портретная обложка книги 600×900 JPEG (до 512 КБ) в `public/images/posts/books/`;
  валидация размера/пикселей/MIME и удаление сгенерированного файла.
- `BookService` — публикация книги только при наличии активной главы (`canPublish()`/`publish()`), снятие с
  публикации, следующий `sort_order`, URL книги/главы и текстовые описания.
- `MediaThumbnailService` — ленивая генерация WebP-превью 480 px и 960 px (`*@2x.webp`) в
  `public/uploads/thumbs/{scope}/…` с mtime-инвалидацией, EXIF-поворотом JPEG через `App\Core\ImageOrientation`,
  версионированием URL и удалением превью файла/каталога; ошибки GD не ломают список (используется оригинал).
- `MediaManagerService` — файловые операции медиатеки: список с поиском/сортировкой, рекурсивный `allFiles()`
  по корню и всем папкам раздела, пагинация, папки до 5 уровней, загрузка с ресайзом до 1920 px и оптимизацией
  веса через `ImageOptimizationService`, мягкое удаление файлов в корзину, восстановление с суффиксом
  `-restored-N`, переименование и перемещение файлов/папок с проверкой путей, символических ссылок и откатом файла
  при неудачной перезаписи ссылок; очистка устаревших превью.
- `MediaTrashService` — хранилище корзины `storage/trash/media/{id}` (`meta.json`, `thumb.webp`, исходник),
  TTL 7 дней, список/удаление/очистка, `purgeExpired()` для CLI, восстановление файла в исходную папку;
  метаданные файла (alt/подпись) сохраняются в `meta.json`.
- `MediaMetadataService` — alt-текст и подпись файлов медиатеки в `storage/media-meta/{scope}/{path}.json`
  (валидация длины, атомарная запись, перенос при rename/move файлов и папок, удаление).
- `MediaReferenceService` — карта использования набора файлов (обложки и HTML-контент), перезапись префиксов папок
  и точная замена пути файла в статьях, книгах и главах; учитывает мягко удалённые статьи, книги и главы через
  `withTrashed()`.
- `MediaLibrarySummaryService` — сводка медиатеки для дашборда: рекурсивно считает файлы и байты по разделам
  `covers`/`editor`, определяет неиспользуемые файлы через `MediaReferenceService::usageMap()`, читает корзину
  `MediaTrashService::all()` и формирует ссылки на раздел, фильтр неиспользуемых, корзину и загрузку.
  `summary()` кэширует результат на `CACHE_TTL_SECONDS` (300 с, инъекция TTL и `clock` для тестов) в файле
  `media-library-summary.json` внутри переданного DI каталога (`storage/cache`): запись атомарная через временный
  файл и `rename`, JSON проверяется по версии и TTL, повреждённый кэш/недоступный каталог приводят к пересчёту;
  без каталога кэширование отключено. `clearCache()` удаляет файл кэша; кэш инвалидируется после успешных
  мутаций в `MediaController`, изменений ссылок на файлы в статьях, книгах, главах и ревизиях, а также
  принудительно через `refreshSummary()`.
- `AdminAttentionService` — пункты блока «Требует внимания» (`items()`) с быстрыми действиями и число проблемных
  пунктов (`totalCount()`) для счётчика в боковом меню и шапке; учитывает скоуп роли (`?int $authorId`, `scope`),
  14-дневный порог черновиков, а пустые категории/теги — только в админском скоупе `all`.
- `AdminSearchService` — глобальный поиск админки через `AdminSearchRepository`: группы статей, книг, глав,
  страниц, категорий и тегов, лимит 20 результатов на группу, статусы/корзина, ссылки редактирования и
  просмотра, экранирование `LIKE` через `ESCAPE '!'` и eager-загрузка книги для глав без N+1.
- `RedirectService` — валидация и CRUD правил редиректов, проверка дублей `source_path` и петель по цепочке
  локальных целей (включая неактивные правила), нормализация пути/цели и `resolve()` для 404 с инкрементом `hits`.
- `NotFoundLogService` — запись 404 только для `GET`/`HEAD` вне статики с нормализацией пути и ограничением 255
  символов, чтение/удаление/очистка агрегированного журнала и безопасное проглатывание ошибок записи с
  логированием через `Logger`.
- `SearchService` — универсальный сниппет результата поиска для `Article|Book|BookChapter|string`:
  `before`/`match`/`after`, подсветка без `|raw`, обрезка по границе слова.
- `BackupService` — CLI-архивация в ZIP: снимок SQLite через `VACUUM INTO` или MySQL-дамп через
  `MySqlDumpService` под именем `database.sqlite`/`database.sql`, файлы `public/images`, `public/uploads`,
  `storage/media-meta` в `files/...`, `manifest.json`, атомарная запись `.part` и ротация `backup-*.zip` по
  `--keep`.
- `MySqlDumpService` — дамп MySQL на чистом PDO: список базовых таблиц через `SHOW FULL TABLES`,
  `SHOW CREATE TABLE`, пакетные `INSERT` до 100 строк, экранирование литералов и отключение проверки внешних
  ключей на время импорта.

## Каталог `src/Filters`

- `ArticleListFilter` и `BookListFilter` — неизменяемые DTO фильтров списков админки. `fromQuery()` разбирает
  query-параметры, отбрасывает неизвестные статусы/типы, проверяет даты и меняет их местами при обратном диапазоне,
  разрешает сортировку только по белому списку и ограничивает `per_page` значениями `10/20/50`.
- `toQuery()` собирает нормализованные параметры для формы, `current_url` и ссылок пагинации; служебные значения
  по умолчанию не попадают в URL.
- `DashboardFilter` — DTO параметров дашборда: `range=7|14|30|90` (по умолчанию 30), `scope=all|mine`
  (редактору всегда `mine`, администратору по умолчанию `all`) и `type=all|article|book|chapter`; неизвестные
  значения заменяются значениями по умолчанию, `toQuery()` сохраняет остальные параметры в ссылках фильтров.

## Каталог `src/Controllers`

Контроллеры объявляются `final` и наследуются от `AbstractController` или `AbstractFrontController`.
`AbstractFrontController` добавляет данные сайдбара: дерево категорий и список тегов.

- `HomeController` — главная страница (свежие статьи, рубрики, теги, статистика), заглушка
  `/coming-soon` и редирект `/dashboard`.
- `BlogController`, `CategoryController`, `TagController` — публичные ленты, пагинация и `page_meta`
  для SEO.
- `SearchController` — единый поиск по опубликованным статьям, книгам и главам через `SearchRepository`,
  форма, сниппеты и `noindex` на странице результатов.
- `PostController` — страница статьи: публикация по slug, хлебные крошки, похожие статьи
  (`ArticleRepository::findRelatedPublished()` по категориям), ссылки на предыдущую и следующую статьи
  (`findPreviousPublished()`/`findNextPublished()`), абсолютный URL для шаринга и схема `Article`.
- `PageController` — публичная статическая страница `/pages/{slug}` с хлебными крошками, сайдбаром и SEO.
- `SitemapController` — XML-карта сайта (статьи, книги и главы, категории, теги, статические страницы) и
  `robots.txt`.
- `AuthController` — вход/выход, безопасный `redirect` (`RedirectValidator`), блокировка после 5 неудачных попыток,
  ответ `429` с `Retry-After`.
- `RssController` — HTML-страница RSS и XML-лента: статьи, опубликованные книги и их главы с общим лимитом
  20 записей.
- `BookController` — публичные `/books` (фильтр по типу и пагинация), карточка книги и глава с оглавлением и
  навигацией; для скрытых и удалённых книг/глав отдаёт 404.
- `AbstractAdminController` — общий контекст админки (`admin_user`, flash, `attention_count` из
  `AdminAttentionService::totalCount()`), проверка владения материалами
  (`canManageContent()`/`requireContentAccess()`: администратору доступны все материалы, редактору только свои),
  разбор выбранных идентификаторов и flash-итоги массовых действий.
- `Admin\DashboardController` — реальные счётчики статей, книг (включая главы), категорий, тегов и медиатеки с
  учётом скоупа роли/владельца, сгруппированные карточки «Контент / Аудитория / Структура», блоки «Требует
  внимания» и «Последние действия», последние статьи, черновики, блок «Запланировано», графики публикаций и
  просмотров с дельтами за выбранный период (`DashboardFilter`), топ материалов с фильтром `type`, виджет
  медиатеки (`MediaLibrarySummaryService`), а для администратора — системная сводка, уведомления наблюдаемости
  (`SystemHealthService`), динамика системных проверок (`SystemCheckHistoryService`: размер БД, свободное место,
  возраст бэкапа, ошибки cron — текущее/предыдущее значение, дельта и inline-столбики), топ 404 и сводка
  редиректов (`SystemStatusService`, `NotFoundLogService`, `RedirectService`). Системная сводка администратора
  включает БД, последний бэкап с возрастом, cron-статусы, проблемы прав и форму очистки кэша Twig; у пунктов
  «Требует внимания» формируются быстрые действия на основе методов репозиториев (`findStaleDraft()`,
  `findOverdueScheduled()`, `findPublishedWithoutCover()` и др.), а для редактора системные данные, уведомления,
  динамика и форма очистки кэша не передаются и не рендерятся. Блоки «Требует внимания» считает
  `AdminAttentionService`, его счётчик выводится в сайдбаре и шапке (только при `attention_count > 0`); для
  администратора в шапке также выводится индикатор наблюдаемости на `/admin#system-health` при наличии
  уведомлений.
- `Admin\GlobalSearchController` — страница `/admin/search`: нормализует запрос, получает сгруппированную
  выдачу из `AdminSearchService` и показывает статусы, ссылки редактирования и открытия/предпросмотра.
- `Admin\ArticleController` — CRUD статей, поиск/фильтры (включая запланированные и корзину), предпросмотр любого
  статуса, быстрые публикация/снятие с публикации, категории/теги, загрузка обложки, мягкое удаление,
  восстановление и окончательное удаление с очисткой просмотров. `Article::isScheduled()` и `Article::isLive()`
  отличают запланированные статьи от опубликованных; `ArticleRepository::paginateForAdmin(ArticleListFilter)`
  разделяет фильтры `published`, `scheduled` и `trashed`, поддерживает тег, автора, диапазон дат, безопасную
  сортировку и размер страницы, а `publishNow()`/`unpublish()` меняют статус; массовые действия
  `bulk` и `ArticleRepository::replaceCategories()` обрабатывают ошибки по каждой статье и пропускают чужие для
  редактора материалы с flash-ошибкой. Списки помечают чужие записи флагом `can_manage`; успешные мутации
  статей и массовые действия сбрасывают кэш сводки медиатеки.
- `Admin\BookController` — CRUD книг и учебников, фильтры по типу/статусу (включая `scheduled`), автору, датам,
  корзине и безопасная сортировка через `BookListFilter`, публикация/снятие с
  публикации (через `BookService`; `publish()` принимает безопасный `redirect` через `RedirectValidator`, по
  умолчанию возвращает в форму редактирования книги), загрузка/выбор обложки через `BookCoverService` и медиатеку, мягкое удаление,
  восстановление с проверкой конфликта `slug` и окончательное удаление с очисткой неиспользуемой обложки;
  предпросмотр книги в публичном шаблоне (`noindex,nofollow`, без записи просмотра); массовые действия `bulk`
  с проверкой правил `BookService` и пропуском чужих для редактора книг с flash-ошибкой; успешные мутации книг
  сбрасывают кэш сводки медиатеки.
- `Admin\BookChapterController` — CRUD глав книги с TinyMCE и `ContentSanitizer`, сортировка, защита последней
  главы опубликованной книги, корзина глав с восстановлением и окончательным удалением, предпросмотр главы в
  публичном шаблоне без записи просмотра; управление главами ограничено владельцем книги; успешные мутации
  глав сбрасывают кэш сводки медиатеки.
- `Admin\MediaController` — страница медиатеки (`index`, query-параметры страницы `scope`, `unused`, `tab=trash`
  читает `media-manager.js`) и JSON-API (`items` с пагинацией/поиском/usage,
  `upload`, `deleteFile`, `bulkDelete`/`bulkMove` с лимитами 100/50 и отчётами, `trash`, `trashThumbnail`,
  `restoreTrash`, `deleteTrash`, `emptyTrash`, `renameFile`, `moveFile`, операции с папками) для страницы и
  модального окна в форме статьи и книги; учитывает использование файлов в книгах и главах. Успешные мутации
  инвалидируют кэш сводки медиатеки, а `refreshSummary()` очищает его принудительно, пишет действие в журнал,
  показывает flash и возвращает на `/admin#media-library`.
- `Admin\CategoryController` — CRUD категорий, защита от циклов, отображение числа связанных статей и серверное
  подтверждение отвязки статей при удалении (`confirm_detach=1`).
- `Admin\TagController` — CRUD тегов, счётчик связанных статей и такое же серверное подтверждение удаления.
- `Admin\PageController` — CRUD статических страниц: заголовок, slug, HTML-контент через `ContentSanitizer`,
  meta description, флаг `show_in_footer`, порядок сортировки, корзина с восстановлением и окончательным удалением.
- `Admin\RevisionController` — история версий, просмотр и восстановление для `article|book|chapter|page`; типы
  перечислены в `ContentRevisionService`, неизвестный тип или материал отдают 404. Ревизии чужих статей, книг и глав
  для редактора закрыты проверкой владельца (`403`), страницы остаются общими; восстановление версии
  сбрасывает кэш сводки медиатеки.
- `Admin\RedirectController` — вкладки «Правила» и «Журнал 404» (`?tab=404`), CRUD редиректов с валидацией и
  flash-сообщениями, создание правила из 404-записи с предзаполненным путём, удаление записи журнала и его очистка.
- `Admin\SettingsController` — редактирование настроек сайта: основные данные, контакты, JSON-список соцсетей и
  пороги наблюдаемости (`observability_backup_max_age_days` 1–365 дней, `observability_disk_used_percent` 1–100%).

## Каталог `src/Security`

- `RedirectValidator` — допускает только локальные пути для `?redirect=`, отсекает абсолютные и
  protocol-relative URL, `\` и управляющие символы.
- `PasswordPolicy` — минимальная длина 12 символов, буква и цифра, запрет распространённых паролей, частей email
  и имени.

## Каталог `src/Install`

- `Installer` — оркестратор установки и lock-файл.
- `RequirementsChecker`, `DatabaseConfig`, `EnvWriter`, `KeyFile`, `InstallSession`, `DemoContent`.
- `InstallException` — ожидаемая ошибка с сообщением для пользователя.

## Каталог `src/Views` и `templates`

- `FrontView` — тонкая обёртка над `Twig\Environment`, возвращающая строку:
    - `render(string $template, array $context = [])` — универсальный рендер;
    - `homePage()`, `comingSoon()`, `blogPage()`, `booksPage()`, `bookPage()`, `bookChapterPage()`,
      `categoryPage()`, `tagPage()`, `postPage()`, `staticPage()`, `sitemap()`;
    - `error404()`, `errorPage(int $status, string $message)`.
- Шаблоны публичных страниц — `templates/pages/`, книги — `templates/pages/books/` (`index`, `show`, `chapter`);
  партиалы книг — `book-card.html.twig`, `book-toc.html.twig`, `book-chapter-navigation.html.twig`.
- Layouts — `templates/layouts/` (`base`, `auth`, `admin`).
- Переиспользуемые блоки — `templates/partials/`; карточки похожих статей — `related-posts.html.twig`.
- RSS-шаблон — `templates/rss/feed.xml.twig`, карта сайта — `templates/sitemap.xml.twig`.

Главная `pages/home.html.twig` состоит из hero-блока со статистикой, свежих материалов (первая статья —
крупная карточка, остальные — компактная сетка), рубрик с вложенными категориями, блока об авторе и тегов.

Страница `pages/post.html.twig` содержит шапку статьи, полноширинную обложку, оглавление для desktop/mobile,
контент с классом `article-content`, теги, кнопки «Поделиться» и блок похожих статей. Оглавление, прогресс чтения
и копирование ссылки реализованы в `public/assets/js/article.js`; без JavaScript статья остаётся полностью читаемой.
На этой же странице условно подключаются локальный Prism.js, плагин нумерации строк и `prism-article.js`
(кнопка копирования); тема вынесена в `public/assets/css/prism-theme.css`. На главной и в списках статей эти
ассеты не загружаются.

В админке `templates/layouts/admin.html.twig` подключает общие скрипты `confirm-actions.js`, `admin-bulk.js`,
`dashboard.js` и `admin-autosave.js`; `media-manager.js` на странице `/admin/media` дополнительно читает
`scope`, `unused` и `tab=trash` из URL. `confirm-actions.js` перехватывает `data-confirm` на формах и кнопках
отправки и публикует `window.adminConfirm()` для `dashboard.js` и `media-manager.js`; `admin-bulk.js`
синхронизирует чекбоксы массового выбора, счётчик и клавиатурные диапазоны (`Shift+Click`, `Shift+Space`,
стрелки, `Home`/`End`). `templates/partials/flash.html.twig` нормализует типы flash (`error` → `danger`,
неизвестные → `info`) и выводит их в `aria-live`-контейнере. Формы материалов дополнительно загружают
`article-editor.js` (TinyMCE) и `article-cover.js`, а формы статей, книг, глав и страниц — партиал
`admin-autosave.html.twig` для локального черновика в `localStorage`.

Подробнее: [Подсветка кода](code-highlighting.md).

## SEO и метаданные

`SeoService` формирует `page_meta`: canonical, Open Graph/Twitter, JSON-LD и абсолютные URL изображений.
Базовый layout выводит эти теги, а `SitemapController` отдаёт `/sitemap.xml` и `/robots.txt`. В production
нужно задать `APP_URL`, иначе canonical и карта сайта строятся от хоста текущего запроса.

Подробнее: [База данных](database.md), [Книги и учебники](books.md), [Пагинация](pagination.md), [Авторизация](auth.md),
[Админка](admin.md), [RSS](rss.md), [SEO и метаданные](seo.md), [Подсветка кода](code-highlighting.md),
[Безопасность](security.md).
