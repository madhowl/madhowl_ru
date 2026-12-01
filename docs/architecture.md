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

## Жизненный цикл HTTP-запроса

1. Точка входа `public/index.php` подключает `src/bootstrap.php` и получает настроенный экземпляр `League\Route\Router`.
2. Если в `.env` установлено `APP_DEBUG=true`, активируется обработчик исключений `filp/whoops`.
3. `Laminas\Diactoros\ServerRequestFactory::fromGlobals()` формирует PSR-7 `ServerRequestInterface`.
4. `$router->dispatch($request)` сопоставляет URI с зарегистрированными маршрутами и через `ApplicationStrategy`
   разрешает нужный контроллер из `league/container`.
5. Контроллер:
    - валидирует входные параметры маршрута и query-параметры (например, `page`);
    - запрашивает данные через сервисы и репозитории;
    - при отсутствии сущности выбрасывает `League\Route\Http\Exception\NotFoundException`;
    - передаёт подготовленный контекст в `FrontView` и получает HTML-строку;
    - оборачивает HTML в `Laminas\Diactoros\Response` через метод `responseWrapper()`.
6. Если выброшено `NotFoundException`, блок `try/catch` в `public/index.php` извлекает `FrontView` из контейнера
   стратегии и возвращает HTML-страницу `error404()` со статусом `404`.
7. `Laminas\HttpHandlerRunner\Emitter\SapiEmitter` отправляет итоговый PSR-7 `ResponseInterface` клиенту.

## Таблица маршрутов

Маршруты регистрируются в `src/bootstrap.php`:

| Метод | Шаблон URI                        | Контроллер и метод           | Назначение                                                       |
|-------|-----------------------------------|------------------------------|------------------------------------------------------------------|
| `GET` | `/`                               | `HomeController::comingSoon` | Временная заглушка главной страницы                              |
| `GET` | `/coming-soon`                    | `HomeController::comingSoon` | Страница-заглушка                                                |
| `GET` | `/blog`                           | `BlogController::index`      | Список всех опубликованных статей с пагинацией (`?page=N`)       |
| `GET` | `/post/{slug:[a-z0-9\-]+}`        | `PostController::show`       | Детальная страница опубликованной статьи                         |
| `GET` | `/categories/{path:[a-z0-9\-/]+}` | `CategoryController::show`   | Страница категории с поддержкой произвольной глубины вложенности |

> **Порядок маршрутов:** статичные маршруты (`/`, `/coming-soon`, `/blog`) регистрируются до маршрутов с регулярными
> выражениями (`{slug}`, `{path}`), чтобы избежать перехвата.

## Контейнер зависимостей

Регистрация выполняется в `src/bootstrap.php` с использованием `League\Container\Container`:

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
```

Правила регистрации:

- `addShared` — для объектов с состоянием или сетевым подключением (`Capsule`, `ConnectionInterface`).
- `add` — для stateless-сервисов, репозиториев и контроллеров.
- Зависимости передаются явно через `addArgument()` / `addArguments()` (без autowiring).

## Описание компонентов по каталогам

### `src/Core`

- `Database.php` — единая точка конфигурации и запуска Eloquent `Capsule` для MySQL и SQLite.
- `Pagination/Page.php` — неизменяемый DTO результата постраничной выборки.
- `Pagination/PaginationPresenter.php` — преобразует `Page` в структуру для шаблона `partials/pagination.html.twig`.

### `src/Services`

Сервисы объявляются `final` и содержат прикладную логику поверх репозиториев:

- `CategoryService` — управление деревом категорий и их связью со статьями:
    - `save(Category \$category): void` — проверяет отсутствие циклических ссылок (`parent_id !== id` и запрет выбора
      любого из потомков в качестве родителя; при нарушении выбрасывает `DomainException`) и сохраняет категорию;
    - `buildPath(Category \(category): string` — собирает полный относительный путь вида `php/laravel/eloquent`; -
      `buildUrl(Category \)category, string \(prefix = '/categories'): string` — возвращает полный URL категории
      (`/categories/php/laravel/eloquent`); - `getTreeWithUrls(): Collection` — возвращает дерево категорий с
      заполненным атрибутом `url` для каждого узла (используется виджетом `partials/sidebar-categories.html.twig`); -
      `getDescendantIdsWithSelf(Category \)category): array` — возвращает список ID самой категории и всех её вложенных
      подкатегорий для агрегированной выборки статей;
    - `attachCategoryDataToArticles(iterable \(articles): void` — за 1 запрос к БД загружает категории и проставляет
      каждой статье атрибут `category` (`name`, иерархический `url`, CSS-класс `badge-<rootSlug>`). ###
      `src/Controllers`  Контроллеры объявляются `final`. Каждый контроллер реализует метод
      `responseWrapper(string \)str, int \(status = 200): ResponseInterface` для упаковки HTML в
      `Laminas\Diactoros\Response`:  - `HomeController`: -
      `comingSoon(ServerRequestInterface \)request): ResponseInterface` — отдаёт HTML страницы-заглушки.
- `BlogController`:
    - `index(ServerRequestInterface \(request): ResponseInterface` — запрашивает страницу опубликованных статей
      (`ArticleRepository::paginatePublished()`), обогащает карточки данными категорий, строит пагинацию для `/blog` и
      передаёт данные в `FrontView::blogPage()`. - `CategoryController`: -
      `show(ServerRequestInterface \)request, array \(args): ResponseInterface` — разбирает иерархический путь `{path}`,
      находит категорию через `CategoryRepository::findByPath()`, строит цепочку хлебных крошек от корня, собирает
      список дочерних категорий, выбирает статьи категории и всех её потомков (`paginatePublishedByCategoryIds`) и
      рендерит `FrontView::categoryPage()`. - `PostController`: -
      `show(ServerRequestInterface \)request, array \(args): ResponseInterface` — находит опубликованную статью по
      `{slug}` (`ArticleRepository::findPublishedBySlug()`), строит хлебные крошки с полной иерархией основной категории
      статьи и рендерит `FrontView::postPage()`. ### `src/Views` и `templates`  - `FrontView` — тонкая обёртка над
      `Twig\Environment`. Не работает с HTTP-объектами и всегда возвращает отрендеренный HTML в виде `string`: -
      `comingSoon(): string` → `coming-soon.html` - `blogPage(array \)context): string` → `front/pages/blog.html.twig`
    - `categoryPage(array \(context): string` → `front/pages/category.html.twig` - `postPage(array \)context): string` →
      `front/pages/post.html.twig`
    - `error404(): string` → `front/pages/page-404.html.twig`

Подробнее о работе с БД и пагинацией: [База данных](database.md), [Пагинация](pagination.md).
