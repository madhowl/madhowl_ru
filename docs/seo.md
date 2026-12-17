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
    'type' => 'website', // или article
    'schemas' => [/* WebSite, BreadcrumbList, Article */],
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

## Canonical и абсолютные URL

`SeoService::canonical()` строит адрес так:

1. Если в `.env` задан `APP_URL`, используется он (без завершающего `/`).
2. Иначе берётся схема и хост текущего запроса.
3. `?page=N` сохраняется только для страниц пагинации со страницы 2.

В production обязательно задайте `APP_URL` — от него зависят canonical, Open Graph и `Sitemap:` в
`robots.txt`.

## JSON-LD

- `WebSite` — на всех публичных страницах: имя, URL, описание, язык, издатель.
- `BreadcrumbList` — если у страницы есть хлебные крошки (блог, категория, тег, статья, статическая страница).
- `Article` — на странице статьи: заголовок, описание, обложка, автор, даты публикации и обновления,
  `mainEntityOfPage`.

## Карта сайта и robots

- `GET /sitemap.xml` — служебные страницы (`/`, `/blog`, `/rss`), все опубликованные статьи,
  категории, теги и статические страницы `/pages/{slug}`. Для статей и сущностей с датой обновления выводится
  `<lastmod>`.
- `GET /robots.txt` — разрешает обход сайта, закрывает `/admin`, `/login`, `/coming-soon` и указывает
  абсолютный адрес карты сайта.

Оба ответа кэшируются на час (`Cache-Control: public, max-age=3600`).

## Проверка

```bash
curl -s http://localhost:8000/ | grep -E 'canonical|og:type|application/ld\+json'
curl -s http://localhost:8000/post/<slug> | grep -E 'og:image|"@type":"Article"'
curl -s http://localhost:8000/sitemap.xml | head
curl -s http://localhost:8000/robots.txt
```

Для `sitemap.xml` полезно проверить XML валидатором или `simplexml_load_string()`.
