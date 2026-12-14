# Поиск по сайту

Публичный поиск доступен по адресу `GET /search?q=…`. Он ищет только среди опубликованных статей
и не показывает черновики, архив и материалы с будущей датой публикации.

## Как работает

1. `SearchController::index()` читает параметр `q`, схлопывает повторные пробелы и ограничивает
   запрос 100 символами.
2. Если запрос короче 2 символов, форма показывается без обращения к базе.
3. `ArticleRepository::paginatePublishedBySearch()` ищет совпадения в трёх полях:
   - `title`;
   - `excerpt`;
   - `content` (включая HTML-разметку статьи).
4. Символы шаблона `LIKE` (`%`, `_`) и обратный слэш вырезаются из запроса, чтобы пользователь
   не мог подменить шаблон и получить все статьи.
5. Сначала выводятся совпадения в заголовке, затем остальные — по дате публикации (сначала новые).
6. Результаты пагинируются по 10 на страницу, параметр `q` сохраняется в ссылках.

## Подсветка и сниппет

`App\Services\SearchService::snippet()` готовит фрагмент текста:

- берёт `excerpt`, а если он пуст — очищенный от тегов `content`;
- находит первое совпадение без учёта регистра (`mb_stripos`);
- возвращает три части: `before`, `match`, `after`;
- добавляет многоточия и обрезает фрагмент по границе слова.

Шаблон `templates/partials/search-result.html.twig` выводит части через обычное экранирование Twig,
а `match` оборачивает в `<mark>`. `|raw` не используется, поэтому HTML из статьи не может попасть
в сниппет как разметка.

## SEO

- Страница результатов закрыта `<meta name="robots" content="noindex, follow">`.
- Canonical строится без параметра `q`; страницы пагинации сохраняют `?page=N`.
- `/search` не добавляется в `sitemap.xml`.

## Ограничение SQLite

В MySQL сравнение `LIKE` регистронезависимо для кириллицы благодаря `utf8mb4_unicode_ci`.
В SQLite `LIKE` без `COLLATE NOCASE` регистронезависим только для латиницы, поэтому на SQLite
поиск по русским словам зависит от регистра. Для production рекомендуется MySQL; ограничение
актуально только для SQLite-установок.

## Файлы

| Файл | Назначение |
|---|---|
| `src/Controllers/SearchController.php` | разбор запроса, пагинация, метаданные |
| `src/Services/SearchService.php` | сниппет и подсветка |
| `src/Repositories/ArticleRepository.php` | `paginatePublishedBySearch()` |
| `templates/pages/search.html.twig` | страница результатов |
| `templates/partials/search-result.html.twig` | карточка результата |
| `templates/partials/nav.html.twig` | форма поиска в шапке |
| `tests/SearchServiceTest.php` | сниппеты и экранирование |
| `tests/ArticleRepositoryTest.php` | выборка, сортировка, wildcard-запросы |

## Проверка вручную

```bash
php -S localhost:8000 -t public public/router.php
curl -s 'http://localhost:8000/search?q=eloquent' | grep -o '<mark>[^<]*</mark>'
curl -s 'http://localhost:8000/search?q=%25' | grep -o 'Введите минимум 2 символа'
```
