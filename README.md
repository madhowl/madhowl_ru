# MVC Project 2026

Блог на собственном MVC-слое на PHP 8.3+: Eloquent, League Route, League Container, Twig, Laminas Diactoros.
Главная страница показывает свежие статьи, рубрики, автора и теги; блог, категории, теги, RSS и админка
доступны.

## Возможности

- главная страница с подборкой свежих материалов и деревом рубрик;
- публичные страницы блога, постов, категорий, тегов и статических страниц `/pages/{slug}`;
- книги и учебники с HTML-главами, обложками 600×900, оглавлением, навигацией по главам и подсветкой кода;
- корзина книг и глав с восстановлением и окончательным удалением;
- статические страницы с HTML-контентом, SEO-метаданными и выводом ссылок в футере;
- настройки сайта в админке: название, автор, описание, контакты (email и короткий текст) и соцсети
  с фолбэком на `config/site.php`;
- RSS: HTML-страница `/rss` и лента `/rss.xml`, включая опубликованные книги и их главы;
- подсветка кода на странице статьи: локальный Prism.js, нумерация строк, копирование и вставка
  код-блоков через TinyMCE;
- SEO: canonical, Open Graph/Twitter, JSON-LD, `/sitemap.xml`, `/robots.txt`;
- закрытая авторизация без регистрации, CSRF, throttling попыток входа и сильная парольная политика;
- авторы и профиль: управление авторами в `/admin/users`, смена своих данных и пароля в `/admin/profile`,
  защита от удаления себя, последнего пользователя и автора с материалами;
- статистика просмотров: дневные агрегаты для статей, книг и глав, карточки статей и книг (включая главы),
  просмотры по типам, график и топ материалов на дашборде, колонка «Просмотры» в списках админки;
- резервное копирование из CLI: ZIP-архив с дампом MySQL/SQLite, файлами и manifest, ротация по `--keep`;
- CSP с nonce, HSTS, санитизация HTML статей, страниц и глав книг и защита каталогов загрузок;
- админка `/admin`: дашборд, статьи, книги и главы, категории, теги, статические страницы, авторы и профиль,
  настройки сайта, медиатека с папками, метаданными, WebP-превью и корзиной, загрузка обложек;
- журнал действий, редиректы и агрегированный журнал 404, история версий материалов, автосохранение форм и
  глобальный поиск по контенту;
- наблюдаемость: расширенная системная сводка, история проверок `bin/system-check.php`, уведомления о критичных
  проблемах и настраиваемые пороги бэкапа и диска в `/admin/settings`;
- поиск по опубликованным статьям, книгам и главам с подсветкой совпадений;
- пошаговый установщик для shared-хостинга: `/install`, CLI, демо-контент;
- MySQL 8 и SQLite как полноценные варианты БД;
- PHPUnit-тесты, PHPStan, Twig lint, Biome и Playwright UX-смоук.

## Быстрый старт

```bash
composer install
cp .env.example .env
# В .env укажите SQLite:
# DB_CONNECTION=sqlite
# DB_DATABASE=/storage/database.sqlite

php bin/db-init.php --driver=sqlite --database=/storage/database.sqlite --fresh \
    --seed=sql/seed_blog_data_deepseek.sql
php bin/create-user.php --email=admin@example.com --password='Vj7#mQ2pLx9a'
php -S localhost:8000 -t public public/router.php
```

Откройте `http://localhost:8000/`, `http://localhost:8000/blog` и `http://localhost:8000/login`.

Для установки на shared-хостинг (Beget) подготовьте `storage/install.key` командой `php bin/install-key.php`
и откройте `/install` либо запустите `php install/install.php` — см. [docs/installation.md](docs/installation.md).

Для MySQL укажите в `.env` параметры подключения (они уже есть в `.env.example`), выполните
`php bin/db-init.php --driver=mysql` и импортируйте сид через `mysql < sql/seed_....sql`.

## Проверки

```bash
composer check
```

Отдельно: `composer cs:check`, `composer test`, `composer stan`, `composer validate --no-check-publish`.

## Документация

Полная документация — в каталоге [`docs/`](docs/README.md):

- [Архитектура](docs/architecture.md);
- [Установка](docs/installation.md);
- [База данных](docs/database.md);
- [Книги и учебники](docs/books.md);
- [Пагинация](docs/pagination.md);
- [Просмотры и статистика](docs/statistics.md);
- [Резервное копирование](docs/backup.md);
- [Авторизация](docs/auth.md);
- [Безопасность](docs/security.md);
- [Админка](docs/admin.md);
- [RSS](docs/rss.md);
- [Поиск](docs/search.md);
- [SEO и метаданные](docs/seo.md);
- [Подсветка кода](docs/code-highlighting.md);
- [Разработка и gitflow](docs/development.md);
- [Релиз 1.0.0](docs/release-1.0.md).

## Версия и лицензия

Текущая версия — **1.0.0**. История изменений — в [CHANGELOG.md](CHANGELOG.md), проект
распространяется по лицензии [MIT](LICENSE).
