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
| Service    | `src/Services`           | Бизнес-правила, работа с иерархией категорий, подготовка доменных данных для списков                            |
| Repository | `src/Repositories`       | Запросы к БД через Eloquent, сборка моделей, коллекций и `Page` DTO                                             |
| Model      | `src/Models`             | Eloquent-модели, отношения, casts, query scopes, вычисляемые аксессоры                                          |
| View       | `src/Views`, `templates` | Рендеринг Twig-шаблонов в HTML-строку                                                                           |
| Core       | `src/Core`               | Инфраструктура: инициализация БД (`Capsule`), пагинация (`Page`, `PaginationPresenter`)                         |

## Схема зависимостей

```mermaid
graph TD
    IDX[public/index.php] --> R[league/route Router]
    R --> C[Controller]
    C --> S[CategoryService]
    C --> AR[ArticleRepository]
    C --> CR[CategoryRepository]
    C --> TR[TagRepository]
    C --> V[FrontView / Twig]
    S --> CR
    AR --> M[Eloquent Models]
    CR --> M
    TR --> M
    AR --> P[Page DTO]
    M --> DB[(MySQL / SQLite)]
    C --> PP[PaginationPresenter]
    PP --> P
```

## Поток запроса

1. Точка входа (`public/index.php`) подключает автозагрузчик через `src/bootstrap.php`.
2. Если в `.env` установлено `APP_DEBUG=true`, активируется обработчик исключений `filp/whoops`.
3. `src/bootstrap.php`:
    - загружает `.env`;
    - создаёт `league/container`;
    - регистрирует Twig, `FrontView`, Capsule, репозитории, сервисы, контроллеры и `PaginationPresenter`;
    - настраивает `league/route` со стратегией `ApplicationStrategy` и возвращает `Router`.
4. `public/index.php` создаёт PSR-7 `ServerRequestInterface` через `ServerRequestFactory::fromGlobals()` и вызывает
   `$router->dispatch($request)`.
5. Роутер вызывает соответствующий контроллер.
6. Контроллер обращается к сервису/репозиторию; при отсутствии сущности выбрасывает
   `League\Route\Http\Exception\NotFoundException`.
7. Репозиторий строит запрос через Eloquent и возвращает модели, коллекции или DTO (`Page`).
8. Контроллер передаёт данные в `FrontView`, получает HTML-строку и оборачивает её в `Laminas\Diactoros\Response` через
   `responseWrapper()`.
9. При выбросе `NotFoundException` блок `try/catch` в `public/index.php` извлекает `FrontView` из контейнера стратегии и
   возвращает страницу `error404()` со статусом `404`.
10. `SapiEmitter` отправляет итоговый HTTP-ответ клиенту.

## Таблица маршрутов

Маршруты регистрируются в `src/bootstrap.php`:

| Метод | Шаблон URI                        | Контроллер и метод           | Назначение                                                       |
|-------|-----------------------------------|------------------------------|------------------------------------------------------------------|
| `GET` | `/`                               | `HomeController::comingSoon` | Временная заглушка главной страницы                              |
| `GET` | `/coming-soon`                    | `HomeController::comingSoon` | Страница-заглушка                                                |
| `GET` | `/blog`                           | `BlogController::index`      | Список всех опубликованных статей с пагинацией (`?page=N`)       |
| `GET` | `/post/{slug:[a-z0-9\-]+}`        | `PostController::show`       | Детальная страница опубликованной статьи                         |
| `GET` | `/tags/{slug:[a-z0-9\-]+}`        | `TagController::show`        | Список опубликованных статей по выбранному тегу с пагинацией     |
| `GET` | `/categories/{path:[a-z0-9\-/]+}` | `CategoryController::show`   | Страница категории с поддержкой произвольной глубины вложенности |

> **Порядок маршрутов:** статичные маршруты (`/`, `/coming-soon`, `/blog`) регистрируются до маршрутов с регулярными
> выражениями (`{slug}`, `{path}`), чтобы избежать перехвата.

## Контейнер зависимостей

Регистрация выполняется в `src/bootstrap.php`:

```php
$container->add(Environment::class, function () use ($basePath): Environment {
    $templatesPath = $_ENV['TEMPLATES_PATH'] ?? 'templates';
    $absolutePath = str_starts_with($templatesPath, '/')
        ? $templatesPath
        : $basePath . '/' . $templatesPath;

    if (!is_dir($absolutePath)) {
        $absolutePath = $basePath . '/templates';
    }

    return new Environment(new FilesystemLoader($absolutePath));
});

$container->add(FrontView::class)
    ->addArgument(Environment::class);

$capsule = Database::boot($basePath);

$container->addShared(Capsule::class, fn (): Capsule => $capsule);
$container->addShared(
    ConnectionInterface::class,
    fn (): ConnectionInterface => $capsule->getConnection()
);

$container->add(ArticleRepository::class);
$container->add(CategoryRepository::class);
$container->add(TagRepository::class);
$container->add(UserRepository::class);
$container->add(PaginationPresenter::class);

$container->add(CategoryService::class)
    ->addArgument(CategoryRepository::class);

$container->add(HomeController::class)
    ->addArgument(FrontView::class);

$container->add(BlogController::class)
    ->addArguments([
        ArticleRepository::class,
        CategoryService::class,
        TagRepository::class,
        PaginationPresenter::class,
        FrontView::class,
    ]);

$container->add(CategoryController::class)
    ->addArguments([
        CategoryRepository::class,
        CategoryService::class,
        ArticleRepository::class,
        TagRepository::class,
        PaginationPresenter::class,
        FrontView::class,
    ]);

$container->add(PostController::class)
    ->addArguments([
        ArticleRepository::class,
        CategoryRepository::class,
        CategoryService::class,
        TagRepository::class,
        FrontView::class,
    ]);

$container->add(TagController::class)
    ->addArguments([
        TagRepository::class,
        ArticleRepository::class,
        CategoryService::class,
        PaginationPresenter::class,
        FrontView::class,
    ]);
```

Правила:

- `addShared` — для объектов с состоянием/подключением (Capsule, Connection).
- `add` — для stateless-сервисов, репозиториев и контроллеров.
- Зависимости передаются явно через `addArgument()` или `addArguments()`.

## Каталог `src/Core`

- `Database.php` — единственное место инициализации Eloquent Capsule для MySQL и SQLite.
- `Pagination/Page.php` — неизменяемый DTO результата постраничной выборки.
- `Pagination/PaginationPresenter.php` — превращает `Page` в массив для Twig-шаблона `partials/pagination.html.twig`.

## Каталог `src/Services`

Сервисы объявляются `final`, инкапсулируют бизнес-правила и координируют работу репозиториев:

- `CategoryService` — управление иерархией категорий и их связью со статьями:
    - `save(Category $category): void` — сохраняет категорию с проверкой отсутствия циклических ссылок
      (`parent_id !== id` и запрет выбора любого из потомков в качестве родителя; при нарушении выбрасывает
      `DomainException`);
    - `buildPath(Category $category): string` — собирает полный относительный путь вида `php/laravel/eloquent` на основе
      цепочки предков;
    - `buildUrl(Category $category, string $prefix = '/categories'): string` — возвращает полный URL категории
      (`/categories/php/laravel/eloquent`);
    - `getTreeWithUrls(): Collection` — возвращает дерево категорий с заполненным атрибутом `url` для каждого узла
      (используется виджетом `partials/sidebar-categories.html.twig`);
    - `getDescendantIdsWithSelf(Category $category): array` — возвращает список ID самой категории и всех её вложенных
      подкатегорий для агрегированной выборки статей;
    - `attachCategoryDataToArticles(iterable $articles): void` — за 1 запрос к БД загружает категории и проставляет
      каждой статье атрибут `category` (`name`, иерархический `url`, CSS-класс `badge-<rootSlug>`).

## Каталог `src/Controllers`

Контроллеры объявляются `final`, принимают PSR-7 `ServerRequestInterface` (и массив параметров маршрута из
`league/route`) и возвращают `Psr\Http\Message\ResponseInterface` через метод `responseWrapper()`:

- `HomeController`:
    - `comingSoon(ServerRequestInterface $request): ResponseInterface` — рендерит страницу-заглушку (временно привязана
      к `/` и `/coming-soon`).
- `BlogController`:
    - `index(ServerRequestInterface $request): ResponseInterface` — обрабатывает список всех опубликованных статей
      (`GET /blog`) с постраничной навигацией, хлебными крошками и данными для сайдбара.
- `CategoryController`:
    - `show(ServerRequestInterface $request, array $args): ResponseInterface` — разбирает иерархический путь `{path}`,
      находит категорию через `CategoryRepository::findByPath()`, строит хлебные крошки от корня, собирает список
      дочерних категорий, выбирает статьи категории и всех её потомков (`paginatePublishedByCategoryIds`) и рендерит
      `FrontView::categoryPage()`. При отсутствии категории выбрасывает `NotFoundException`.
- `PostController`:
    - `show(ServerRequestInterface $request, array $args): ResponseInterface` — находит опубликованную статью по
      `{slug}` (`ArticleRepository::findPublishedBySlug()`), строит хлебные крошки с полной иерархией основной категории
      статьи и рендерит `FrontView::postPage()`. При отсутствии статьи выбрасывает `NotFoundException`.
- `TagController`:
    - `show(ServerRequestInterface $request, array $args): ResponseInterface` — находит тег по `{slug}`
      (`TagRepository::findBySlug()`), выбирает опубликованные статьи этого тега
      (`ArticleRepository::paginatePublishedByTagId()`), строит пагинацию и рендерит `FrontView::tagPage()`. При
      отсутствии тега выбрасывает `NotFoundException`.

## Каталог `src/Views` и `templates`

- `FrontView` — тонкая обёртка над `Twig\Environment`, возвращающая отрендеренный HTML в виде строки (`string`):
    - `comingSoon(): string` → `coming-soon.html`
    - `blogPage(array $context): string` → `front/pages/blog.html.twig`
    - `categoryPage(array $context): string` → `front/pages/category.html.twig`
    - `tagPage(array $context): string` → `front/pages/tag.html.twig`
    - `postPage(array $context): string` → `front/pages/post.html.twig`
    - `error404(): string` → `front/pages/page-404.html.twig`

Подробнее о работе с БД и пагинацией: [База данных](database.md), [Пагинация](pagination.md).
