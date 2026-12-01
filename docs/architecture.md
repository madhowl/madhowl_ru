# Архитектура

## Обзор слоёв

Приложение разделено на слои. Зависимости направлены сверху вниз: контроллер знает о сервисе, сервис — о репозитории,
репозиторий — о модели Eloquent. Модель знает только о БД.

```
Controller → Service → Repository → Eloquent Model → Database
     │
     └── View (Twig)
```

| Слой       | Каталог                  | Ответственность                                   |
|------------|--------------------------|---------------------------------------------------|
| Controller | `src/Controllers`        | Приём HTTP-запроса, валидация входа, выбор ответа |
| Service    | `src/Services`           | Бизнес-сценарии, координация репозиториев         |
| Repository | `src/Repositories`       | Запросы к БД, сборка DTO/коллекций                |
| Model      | `src/Models`             | Eloquent-модели, отношения, casts, scopes         |
| View       | `src/Views`, `templates` | Подготовка данных для Twig и рендеринг            |
| Core       | `src/Core`               | Инфраструктура: БД, пагинация                     |

## Схема зависимостей

```mermaid
graph TD
    C[Controller] --> S[Service]
    C --> V[View / Twig]
    S --> R[Repository]
    R --> M[Eloquent Model]
    R --> P[Page DTO]
    M --> DB[(Database)]
    C --> PP[PaginationPresenter]
    PP --> P
```

## Поток запроса

1. Точка входа (`public/index.php`) подключает автозагрузчик через `src/bootstrap.php`.
2. `src/bootstrap.php`:
    - загружает `.env`;
    - создаёт `league/container`;
    - регистрирует Twig, `FrontView`, Capsule, репозитории, сервисы, контроллеры и `PaginationPresenter`;
    - настраивает `league/route` с `ApplicationStrategy` и возвращает `Router`.
3. `public/index.php` передаёт PSR-7 запрос в `$router->dispatch($request)`.
4. Роутер вызывает контроллер.
5. Контроллер обращается к сервису/репозиторию.
6. Репозиторий строит запрос через Eloquent и возвращает модели или DTO (`Page`).
7. Контроллер передаёт данные в `FrontView`, получает HTML-строку и оборачивает её в PSR-7 `ResponseInterface`
   (`Laminas\Diactoros\Response`).
8. `SapiEmitter` отправляет ответ клиенту. При выбросе `NotFoundException` `public/index.php` рендерит страницу 404
   через `FrontView::error404()`.

## Контейнер зависимостей

Регистрация выполняется в `src/bootstrap.php`:

```php
$container->add(Environment::class, function () use ($basePath): Environment {
    // ...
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
```

Правила:

- `addShared` — для объектов с состоянием/подключением (Capsule, Connection).
- `add` — для stateless-сервисов, репозиториев и контроллеров.
- Зависимости передаются через `addArgument()` или `addArguments()`.

## Каталог `src/Core`

- `Database.php` — единственное место инициализации Eloquent Capsule.
- `Pagination/Page.php` — неизменяемый DTO результата постраничной выборки.
- `Pagination/PaginationPresenter.php` — превращает `Page` в массив для Twig.

## Каталог `src/Services`

Сервисы объявляются `final`, инкапсулируют бизнес-правила и координируют работу репозиториев:

- `CategoryService` — управление иерархией категорий:
    - `save(Category \$category): void` — сохраняет категорию с проверкой отсутствия циклических ссылок
      (`parent_id !== id` и запрет выбора потомка в качестве родителя; при нарушении выбрасывает `DomainException`);
    - `buildPath(Category \(category): string` — формирует иерархический путь вида `php/laravel/eloquent` на основе
      цепочки предков; - `buildUrl(Category \)category, string \(prefix = '/categories'): string` — собирает полный URL
      категории; - `getTreeWithUrls(): Collection` — возвращает дерево категорий с заполненным атрибутом `url` для
      каждого узла (используется для сайдбара); - `getDescendantIdsWithSelf(Category \)category): array` — возвращает
      массив ID самой категории и всех её потомков.

## Каталог `src/Controllers`

Контроллеры объявляются `final`, принимают PSR-7 `ServerRequestInterface` (и массив параметров маршрута из
`league/route`) и возвращают `Psr\Http\Message\ResponseInterface`:

- `HomeController`:
    - `comingSoon(ServerRequestInterface \(request): ResponseInterface` — рендерит страницу-заглушку (временно привязана
      к `/` и `/coming-soon`). - `BlogController`: - `index(ServerRequestInterface \)request): ResponseInterface` —
      обрабатывает список всех опубликованных статей (`GET /blog`) с постраничной навигацией, хлебными крошками и
      данными для сайдбара.
- `CategoryController`:
    - `show(ServerRequestInterface request, array args): ResponseInterface` — обрабатывает иерархические URL категорий
      (`GET /categories/{path:[a-z0-9\-/]+}`): находит категорию через `CategoryRepository::findByPath()`, строит
      хлебные крошки, собирает дерево категорий для сайдбара и выполняет постраничную выборку опубликованных статей
      категории и всех её потомков. При отсутствии категории выбрасывает `NotFoundException`.

## Каталог `src/Views`

- `FrontView` — обёртка над `Twig\Environment`, возвращающая отрендеренный HTML в виде строки (`string`):
    - `comingSoon(): string` — шаблон `coming-soon.html`;
    - `blogPage(array \(context): string` — шаблон `front/pages/blog.html.twig`; -
      `categoryPage(array \)context): string` — шаблон `front/pages/category.html.twig`;
    - `error404(): string` — шаблон `front/pages/page-404.html.twig`.

Подробнее: [База данных](database.md), [Пагинация](pagination.md).
