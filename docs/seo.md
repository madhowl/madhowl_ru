# SEO и метаданные

Публичные страницы получают метаданные через `App\Services\SeoService`. Сервис собирает canonical,
Open Graph/Twitter-теги и JSON-LD, а шаблон `templates/layouts/base.html.twig` выводит их в `<head>`.

## Контекст `page_meta`

Контроллер передаёт в Twig массив `page_meta`:

```php
[
    'title' => 'MADHOWL — Блог',
    'description' => 'Статьи и практические заметки…',
    'canonical' => 'https://example.com/blog',
    'image' => 'https://example.com/images/default-cover.jpg',
    'image_alt' => 'MADHOWL — Блог',
    'type' => 'website', // или article, book
    'schemas' => [/* WebSite, BreadcrumbList, Article|Book|Chapter */],
]
```

`base.html.twig` использует `page_meta` для:

- `<title>` и `<meta name="description">`;
- `<link rel="canonical">`;
- `og:site_name`, `og:locale`, `og:type`, `og:title`, `og:description`, `og:url`, `og:image`
  и размеров изображения;
- `twitter:card`, `twitter:title`, `twitter:description`, `twitter:image`;
- `<script type="application/ld+json">` для каждой схемы.

Страницы без `page_meta` (404 и ошибки) выводят базовое описание сайта и закрываются
`<meta name="robots" content="noindex">`.

Страница поиска `/search` получает `page_meta`, но дополнительно переопределяет блок `robots`
в `base.html.twig` на `noindex, follow`; в `sitemap.xml` она не входит.

Для книг и глав используются отдельные методы:

- `SeoService::forBook()` — `og:type = book`, схема `Book` (`bookFormat: EBook`, `alternativeHeadline` из
  подзаголовка, автор, издатель, даты); описание берётся из `annotation`, затем `subtitle`, затем
  `meta_description` (до 200 символов после `strip_tags`).
- `SeoService::forBookChapter()` — `og:type = article`, схема `Chapter` с `isPartOf` → `Book`; описание —
  первые 200 символов очищенного от тегов `content` главы, изображение — обложка книги.

## Canonical и абсолютные URL

`SeoService::canonical()` строит адрес так:

1. Если в `.env` задан `APP_URL`, используется он (без завершающего `/`).
2. Иначе берётся схема и хост текущего запроса.
3. `?page=N` сохраняется только для страниц пагинации со страницы 2.

В production обязательно задайте `APP_URL` — от него зависят canonical, Open Graph и `Sitemap:` в
`robots.txt`.

## JSON-LD

- `WebSite` — на всех публичных страницах: имя, URL, описание, язык, издатель.
- `BreadcrumbList` — если у страницы есть хлебные крошки (блог, категория, тег, статья, статическая страница,
  каталог книг, карточка книги и глава).
- `Article` — на странице статьи: заголовок, описание, обложка, автор, даты публикации и обновления,
  `mainEntityOfPage`.
- `Book` — на карточке книги: `name`, `url`, `description`, `image`, `author`, `publisher`, даты, при наличии
  `subtitle` — `alternativeHeadline`.
- `Chapter` — на странице главы: `name`, `url`, `mainEntityOfPage`, `description`, `isPartOf` → `Book`,
  даты публикации/обновления.

## Карта сайта и robots

- `GET /sitemap.xml` — служебные страницы (`/`, `/blog`, `/books`, `/rss`), все опубликованные статьи,
  опубликованные книги и их главы, категории, теги и статические страницы `/pages/{slug}`. Для статей, книг,
  глав и сущностей с датой обновления выводится `<lastmod>`. Черновики, архив, запланированные и мягко
  удалённые книги/главы в карту не попадают.
- `GET /robots.txt` — разрешает обход сайта, закрывает `/admin`, `/login`, `/coming-soon` и указывает
  абсолютный адрес карты сайта.

Оба ответа кэшируются на час (`Cache-Control: public, max-age=3600`).

## Проверка

```bash
curl -s http://localhost:8000/ | grep -E 'canonical|og:type|application/ld\+json'
curl -s http://localhost:8000/post/<slug> | grep -E 'og:image|"@type":"Article"'
curl -s http://localhost:8000/books/<slug> | grep -E 'og:type|"@type":"Book"'
curl -s http://localhost:8000/books/<bookSlug>/chapters/<chapterSlug> | grep '"@type":"Chapter"'
curl -s http://localhost:8000/sitemap.xml | head
curl -s http://localhost:8000/robots.txt
```

Для `sitemap.xml` полезно проверить XML валидатором или `simplexml_load_string()`.
