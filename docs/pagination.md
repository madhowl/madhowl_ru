# Пагинация

В проекте используется собственная DTO-пагинация. Она не зависит от `illuminate/pagination`, полностью контролируется приложением и отдаёт данные в формате, который ожидает Twig-шаблон.

## Зачем DTO, а не `LengthAwarePaginator`

- `LengthAwarePaginator` вне Laravel требует настройки `currentPageResolver` / `currentPathResolver`.
- Шаблон проекта (`templates/partials/pagination.html.twig`) ожидает собственный формат `pagination.pages`.
- DTO проще тестировать и менять, не подтягивая лишние зависимости.

Компоненты:

| Класс | Файл | Роль |
|---|---|---|
| `Page` | `src/Core/Pagination/Page.php` | Неизменяемый результат страницы |
| `PaginationPresenter` | `src/Core/Pagination/PaginationPresenter.php` | Преобразование `Page` в массив для Twig |

## DTO `Page`

```php
namespace App\Core\Pagination;

final class Page
{
    public function __construct(
        public readonly Collection $items,
        public readonly int $total,
        public readonly int $perPage,
        public readonly int $currentPage,
    );
}
```

Свойства:

| Свойство | Описание |
|---|---|
| `items` | Коллекция элементов текущей страницы (`Illuminate\Support\Collection`) |
| `total` | Общее число элементов |
| `perPage` | Размер страницы |
| `currentPage` | Текущая страница (нормализованная) |

Методы:

| Метод | Возвращает |
|---|---|
| `lastPage()` | Номер последней страницы (`>= 1`) |
| `offset()` | Смещение `(currentPage - 1) * perPage` |
| `from()` | Номер первого элемента на странице (0, если пусто) |
| `to()` | Номер последнего элемента на странице (0, если пусто) |
| `hasPrevious()` | `currentPage > 1` |
| `hasNext()` | `currentPage < lastPage()` |
| `isEmpty()` | Коллекция пуста |

Нормализация в конструкторе:

- `total` не может быть меньше 0;
- `perPage` не может быть меньше 1;
- `currentPage` зажимается в диапазон `[1, lastPage]`;
- при `total = 0` `lastPage = 1`, `currentPage = 1`.

## Репозиторий

`ArticleRepository::paginatePublished()`:

```php
public function paginatePublished(int $page = 1, int $perPage = 10): Page
{
    $perPage = max(1, $perPage);
    $total = $this->countPublished();
    $lastPage = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, $page), $lastPage);

    $items = Article::query()
        ->published()
        ->orderByDesc('published_at')
        ->orderByDesc('id')
        ->forPage($page, $perPage)
        ->get();

    return new Page($items, $total, $perPage, $page);
}
```

Особенности:

- Сначала считается `total`, затем `page` клампится, и только потом выполняется выборка — `Page` и данные всегда согласованы.
- Сортировка `published_at DESC, id DESC` стабильна для одинаковых дат.
- Два запроса: `COUNT(*)` и выборка страницы.

## Presenter

```php
$pagination = $presenter->present(
    page: $result,
    path: '/blog',
    query: ['category' => 'php'],
    onEachSide: 2,
);
```

`present(Page $page, string $path, array $query = [], int $onEachSide = 2): array`

Возвращает:

```php
[
    'pages' => [
        ['number' => 1, 'url' => '/blog?category=php&page=1', 'active' => false, 'dots' => false],
        ['number' => 2, 'url' => '/blog?category=php&page=2', 'active' => false, 'dots' => false],
        ['number' => 3, 'url' => '/blog?category=php&page=3', 'active' => true,  'dots' => false],
        ['number' => null, 'url' => null, 'active' => false, 'dots' => true],
        ['number' => 12, 'url' => '/blog?category=php&page=12', 'active' => false, 'dots' => false],
    ],
    'current_page' => 3,
    'last_page' => 12,
    'total' => 118,
    'per_page' => 10,
    'from' => 21,
    'to' => 30,
]
```

Правила:

- Всегда показываются первая и последняя страницы.
- Вокруг текущей — до `onEachSide` страниц с каждой стороны.
- Разрывы обозначаются элементом с `dots => true`.
- URL сохраняет переданные query-параметры; `null`-значения отбрасываются.
- При `lastPage <= 1` возвращается одна страница (`pages = [1]`).

## Интеграция с контроллером и Twig

```php
$page = max(1, (int) ($_GET['page'] ?? 1));
$result = $articleRepository->paginatePublished($page, 10);

$pagination = $presenter->present(
    $result,
    parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/',
    array_diff_key($_GET, ['page' => true]),
);

echo $twig->render('pages/blog.html.twig', [
    'posts' => $result->items,
    'pagination' => $pagination,
]);
```

Шаблон `templates/pages/blog.html.twig` ожидает:

- `posts` — коллекция статей текущей страницы;
- `pagination` — массив из `present()`.

`templates/partials/pagination.html.twig`:

```twig
<nav class="pagination-custom" aria-label="Навигация по страницам">
    {% for page in pagination.pages %}
        {% if page.dots %}
            <span class="page-dots" aria-hidden="true">…</span>
        {% else %}
            <a href="{{ page.url }}" class="page-link{% if page.active %} active{% endif %}"
               {% if page.active %}aria-current="page"{% endif %}>{{ page.number }}</a>
        {% endif %}
    {% endfor %}
</nav>
```

## Крайние случаи

| Ситуация | Поведение |
|---|---|
| `total = 0` | `lastPage = 1`, `currentPage = 1`, `items` пусто, `from = to = 0` |
| `page = 0` или отрицательный | Клампится к 1 |
| `page > lastPage` | Клампится к `lastPage` |
| `perPage = 0` | Клампится к 1 |
| Одна страница | `pages = [1]` |
| Много страниц | Появляются `dots` |

## Настройка

- **Размер страницы:** передайте второй аргумент `paginatePublished($page, 20)`.
- **Ширина окна:** передайте `onEachSide` в `present()` (например, `1` или `3`).
- **Свои query-параметры:** передайте их в `query`; `page` добавляется автоматически.
- **Другой путь:** передайте нужный `path` (`/blog`, `/category/php` и т.д.).

## Ограничения

- Используется offset-пагинация: на очень больших смещениях (`OFFSET` сотни тысяч) запросы замедляются.
- Для больших объёмов данных стоит перейти на keyset-пагинацию (по `published_at, id`); текущий DTO можно сохранить, добавив отдельный метод репозитория.
- `COUNT(*)` выполняется на каждую страницу. Для блога это приемлемо; при необходимости можно кэшировать `total`.

## Проверка

Рекомендуемые smoke-сценарии:

1. `total = 0` — пустая выборка, `lastPage = 1`.
2. Первая, средняя и последняя страницы.
3. `page = 0`, `page = -5`, `page = 9999` — клампинг.
4. Корректность `from` / `to`.
5. Наличие `dots` при большом числе страниц.
6. Рендер `partials/pagination.html.twig` для каждого случая.
7. Прогон на MySQL и SQLite.
