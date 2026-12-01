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

1. Точка входа (`public/index.php`) подключает автозагрузчик.
2. `src/bootstrap.php`:
    - загружает `.env`;
    - создаёт `league/container`;
    - регистрирует Twig, `FrontView`, Capsule, репозитории, сервисы и `PaginationPresenter`;
    - настраивает `league/route` и возвращает `Router`.
3. Роутер вызывает контроллер.
4. Контроллер обращается к сервису/репозиторию.
5. Репозиторий строит запрос через Eloquent и возвращает модели или DTO (`Page`).
6. Контроллер передаёт данные в `FrontView`, тот рендерит Twig-шаблон.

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

$container->add(CategoryService::class)
    ->addArgument(CategoryRepository::class);

$container->add(PaginationPresenter::class);

$container->add(HomeController::class)
    ->addArgument(FrontView::class);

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
- `add` — для stateless-сервисов и репозиториев.
- Зависимости можно передавать через `addArgument()` (как у `FrontView` и `CategoryService`).

## Каталог `src/Core`

- `Database.php` — единственное место инициализации Eloquent Capsule.
- `Pagination/Page.php` — неизменяемый DTO результата постраничной выборки.
- `Pagination/PaginationPresenter.php` — превращает `Page` в массив для Twig.

## Каталог `src/Services`

Сервисы объявляются `final`, инкапсулируют бизнес-правила и координируют работу репозиториев:

- `CategoryService` — управление иерархией категорий:
    - `save(Category \(category): void` — сохраняет категорию с проверкой отсутствия циклических ссылок
      (`parent_id !== id` и запрет выбора потомка в качестве родителя; при нарушении выбрасывает `DomainException`); -
      `buildPath(Category \)category): string` — формирует иерархический путь вида `news/tech/php` на основе цепочки
      предков;
    - `buildUrl(Category category, string prefix = '/categories'): string` — собирает полный URL категории.

## Каталог `src/Controllers`

Контроллеры объявляются `final`, принимают PSR-7 `ServerRequestInterface` (и массив параметров маршрута из
`league/route`) и возвращают `Psr\Http\Message\ResponseInterface` (через `Laminas\Diactoros\Response`):

- `HomeController`:
    - `comingSoon(ServerRequestInterface $request): ResponseInterface` — рендерит страницу-заглушку (временно привязана
      к `/` и `/coming-soon`).
- `CategoryController`:
    - `show(ServerRequestInterface $request, array $args): ResponseInterface` — обрабатывает иерархические URL категорий
      (`/categories/{path:[a-z0-9\-/]+}`): находит категорию через `CategoryRepository::findByPath()`, строит хлебные
      крошки, собирает дерево категорий для сайдбара, выполняет постраничную выборку опубликованных статей текущей
      категории и всех её потомков. При отсутствии категории выбрасывает `League\Route\Http\Exception\NotFoundException`
      (перехватывается в `public/index.php` и отдаёт `FrontView::error404()` со статусом `404`).

## Каталог `src/Views`

- `FrontView` — обёртка над `Twig\Environment`, возвращающая отрендеренный HTML в виде строки (`string`):
    - `comingSoon(): string` — шаблон `coming-soon.html`;
    - `categoryPage(array $context): string` — шаблон `front/pages/category.html.twig`;
    - `error404(): string` — шаблон `front/pages/page-404.html.twig`.

Подробнее: [База данных](database.md), [Пагинация](pagination.md).
