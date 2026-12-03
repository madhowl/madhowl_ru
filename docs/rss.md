# RSS

## Маршруты

| Метод | URI | Ответ |
|---|---|---|
| `GET` | `/rss` | HTML-страница с последними материалами |
| `GET` | `/rss.xml` | RSS 2.0 (`application/rss+xml; charset=UTF-8`) |

RSS-лента строится по 20 последним опубликованным статьям (`Article::scopePublished()`), сортировка —
`published_at DESC, id DESC`.

## Ссылки

- Абсолютные ссылки формируются из `APP_URL` (конфиг `site.url`).
- В `<head>` публичных страниц подключён `<link rel="alternate" type="application/rss+xml">`.
- В навигации ссылка ведёт на HTML-страницу `/rss`, кнопка подписки — на `/rss.xml`.

## Экранирование

XML-шаблон `templates/rss/feed.xml.twig` использует стандартное экранирование Twig. Описание статьи получается из
`excerpt` (или первых 300 символов `content` после `strip_tags`) и экранируется как текст.

## Проверка

```bash
curl -I http://localhost:8000/rss.xml
# Content-Type: application/rss+xml; charset=UTF-8

php -r '$x = simplexml_load_file("http://localhost:8000/rss.xml"); var_dump($x !== false);'
```

Дополнительно проверьте статью с символами `&`, `<`, `>` в заголовке/описании: XML должен оставаться валидным.
