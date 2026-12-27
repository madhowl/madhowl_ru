# RSS

## Маршруты

| Метод | URI | Ответ |
|---|---|---|
| `GET` | `/rss` | HTML-страница с последними материалами (относительные ссылки) |
| `GET` | `/rss.xml` | RSS 2.0 (`application/rss+xml; charset=UTF-8`), абсолютные URL |

Лента собирает до 20 последних записей из трёх источников:

- опубликованные статьи (`Article::published()`, `ArticleRepository::findLatestPublished()`);
- опубликованные книги и учебники (`Book::published()`, `BookRepository::findPublishedForFeed()`);
- главы опубликованных книг (`BookRepository::findLatestChaptersForFeed()` — только книги из `Book::published()`).

Черновики, архив, мягко удалённые записи (корзина) и материалы с будущей датой публикации исключены.
Дата записи:

- статья — `published_at`, при отсутствии `created_at`;
- книга — `published_at`, при отсутствии `created_at`;
- глава — `created_at`, при отсутствии `published_at` книги.

Все источники объединяются, сортируются по дате (при равенстве — по `id` через `crc32` абсолютного URL) и
обрезаются общим лимитом 20. HTML-страница `/rss` получает относительные ссылки и поля `kind_label`
(«Статья», «Книга», «Глава»), а `/rss.xml` — абсолютные `url`/`guid`.

## Описания и guid

- Статья: `excerpt` без HTML-тегов или первые 300 символов очищенного `content`.
- Книга: аннотация, затем подзаголовок, затем `meta_description` (до 300 символов).
- Глава: первые 300 символов очищенного от тегов `content`.
- Автор: имя автора статьи/книги, а если связи нет — автор из настроек сайта.
- `guid` — абсолютный URL материала (`/post/{slug}`, `/books/{slug}` или `/books/{bookSlug}/chapters/{chapterSlug}`),
  поэтому записи разных типов уникальны.
- В HTML-странице у каждой записи выводится бейдж типа, дата, заголовок-ссылка и краткое описание.

## Ссылки и кэширование

- Абсолютные ссылки формируются из `APP_URL` (конфиг `site.url`).
- В `<channel>` ленты `/rss.xml` элемент `<atom:link rel="self">` указывает на абсолютный URL `/rss.xml`.
- В `<head>` публичных страниц подключён `<link rel="alternate" type="application/rss+xml">`.
- В навигации ссылка ведёт на HTML-страницу `/rss`, кнопка подписки — на `/rss.xml`.
- XML-ответ отдаётся с `Cache-Control: public, max-age=300`.

## Экранирование

XML-шаблон `templates/rss/feed.xml.twig` использует стандартное экранирование Twig. Описания очищаются от тегов
и экранируются как текст; заголовки и имена авторов также экранируются. `|raw` не используется.

## Файлы

| Файл | Назначение |
|---|---|
| `src/Controllers/RssController.php` | сбор ленты, сортировка, лимит 20, XML и HTML |
| `src/Repositories/ArticleRepository.php` | `findLatestPublished()` |
| `src/Repositories/BookRepository.php` | `findPublishedForFeed()`, `findLatestChaptersForFeed()` |
| `templates/rss/feed.xml.twig` | RSS 2.0 XML |
| `templates/pages/rss.html.twig` | HTML-страница `/rss` |
| `tests/RssFeedTest.php` | XML-экранирование, книги/главы, лимит и исключения |

Подробнее о книгах и главах — в [books.md](books.md).

## Проверка

```bash
curl -I http://localhost:8000/rss.xml
# Content-Type: application/rss+xml; charset=UTF-8

php -r '$x = simplexml_load_file("http://localhost:8000/rss.xml"); var_dump($x !== false);'
```

Дополнительно проверьте:

- опубликованная книга и её глава присутствуют в `/rss` и `/rss.xml`;
- черновик, архив, запланированная и мягко удалённая книга/глава в ленту не попадают;
- статья/книга с символами `&`, `<`, `>` в заголовке/описании не ломает валидность XML;
- общее количество записей не превышает 20 и соблюдает сортировку по дате.
