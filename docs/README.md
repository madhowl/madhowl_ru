# Документация MVC Project 2026

Добро пожаловать в документацию проекта. Здесь описано, как устроено приложение, как с ним работать и каких соглашений придерживаться.

## О проекте

`mvc-2026` — небольшой блог на собственном MVC-слое без Laravel-скелета. Используется только Eloquent ORM из пакета `illuminate/database`.

| Компонент | Технология |
|---|---|
| Язык | PHP 8.3 |
| HTTP-роутинг | `league/route` |
| DI-контейнер | `league/container` |
| Шаблонизация | `twig/twig` |
| ORM | `illuminate/database` (Eloquent, standalone) |
| Конфигурация | `vlucas/phpdotenv` |
| БД | MySQL (основная) и SQLite (полноценная альтернатива) |
| Тесты | `phpunit/phpunit` |
| Статический анализ | `phpstan/phpstan` |
| Стиль кода | `friendsofphp/php-cs-fixer` (`@PER-CS`, strict types) |

## Карта документации

- [Архитектура](architecture.md) — слои приложения, DI, поток запроса, маршруты.
- [Установка](installation.md) — веб-мастер `/install` и CLI для shared-хостинга, демо-контент.
- [База данных и модели](database.md) — Eloquent, Capsule, схема, SQLite, модели, отношения.
- [Книги и учебники](books.md) — книги, главы, корзина, обложки, публичные страницы, поиск, RSS и SEO.
- [Пагинация](pagination.md) — DTO `Page`, presenter, интеграция с Twig.
- [Просмотры и статистика](statistics.md) — дневные агрегаты просмотров, дашборд и счётчики в админке.
- [Резервное копирование](backup.md) — CLI-архив БД и файлов, ротация, cron и восстановление.
- [Авторизация](auth.md) — вход, сессии, CSRF, ограничение попыток.
- [Безопасность](security.md) — CSP/HSTS, санитизация HTML, throttling, загрузки и чек-лист развёртывания.
- [Админка](admin.md) — дашборд, статьи, книги и главы, категории, теги, статические страницы, авторы и профиль,
  настройки сайта, обложки, корзина, редиректы и журнал 404.
- [RSS](rss.md) — HTML-страница и XML-лента, включая книги и их главы.
- [Поиск](search.md) — `/search` по статьям, книгам и главам, сниппеты, подсветка и ограничение SQLite.
- [SEO и метаданные](seo.md) — canonical, Open Graph, JSON-LD, sitemap и robots.
- [Подсветка кода](code-highlighting.md) — локальный Prism, номера строк, копирование и код-блоки TinyMCE.
- [Релиз 1.0.0](release-1.0.md) — объём релиза, результаты проверок, порядок выпуска и отката.
- [Разработка](development.md) — установка, команды, проверки, gitflow и выпуск релиза.
- [План пакета 5: книги и учебники](plan-package-5.md) — исходный план реализованного пакета.
- [ТЗ: развитие дашборда админки (этапы 1–3, выполнено)](plan-admin-dashboard-next.md) — кэш сводки медиатеки,
  расширенная системная сводка, действия блока «Требует внимания» и наблюдаемость дашборда.
- [Исторический план P0+P1](plan-p0-p1.md) — ранние работы по RSS, авторизации, админке и SQLite.
- [Исторический план развития админки](plan-admin-improvements.md) — корзина, ревизии, медиатека,
  системный статус, редиректы, 404 и UX-доступность.

## Быстрый старт

Для локальной разработки:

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

Для установки на хостинг с Beget используйте `install/install.php` или `/install` — см. [installation.md](installation.md).

Минимальный `.env`:

```dotenv
TEMPLATES_PATH=templates
APP_DEBUG=true
APP_URL=http://localhost:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=blog-2026
DB_USERNAME=admin
DB_PASSWORD=admin

# Вариант для SQLite
# DB_CONNECTION=sqlite
# DB_DATABASE=/storage/database.sqlite
```

Схема и тестовые данные лежат в `sql/`:

- `sql/create.sql` — структура таблиц MySQL;
- `sql/seed_*.sql` — наборы демо-статей;
- `src/Core/Schema.php` — переносимая схема для MySQL/SQLite;
- `bin/db-init.php` — создание схемы и импорт сида;
- `bin/create-user.php` — создание администратора.

## Структура проекта

```
src/
├── bootstrap.php              # сборка контейнера и роутера
├── Controllers/               # HTTP-контроллеры
├── Core/
│   ├── Database.php           # инициализация Eloquent Capsule
│   ├── Schema.php             # переносимая схема MySQL/SQLite
│   ├── Session.php            # сессия
│   ├── RequestContext.php     # HTTPS/IP клиента
│   ├── SecurityHeaders.php    # CSP, HSTS и hardening-заголовки
│   ├── LoginThrottle.php      # счётчики неудачных входов
│   ├── Csrf.php               # CSRF-токены
│   ├── Flash.php              # flash-сообщения
│   └── Pagination/            # DTO Page и PaginationPresenter
├── Security/                  # RedirectValidator, PasswordPolicy
├── Install/                   # мастер установки: схемы, .env, демо-контент
├── Http/Middleware/           # AuthMiddleware, CsrfMiddleware
├── Models/                    # Eloquent-модели
├── Repositories/              # доступ к данным
├── Services/                  # бизнес-логика
└── Views/                     # обёртки над Twig
bin/                           # db-init.php, create-user.php, install-key.php, sanitize-content.php
install/                       # веб-мастер /install и CLI-сценарий
config/                        # site.php
templates/                     # Twig-шаблоны
sql/                           # схема и сиды
docs/                          # эта документация
```

## Соглашения

- **Модели не объявляются `final`** — Eloquent рассчитан на наследование и тестовые двойники.
- **Репозитории, сервисы и DTO — `final`** — слой логики не предполагает наследования.
- Все PHP-файлы начинаются с `declare(strict_types=1);`.
- Стиль кода проверяется `php-cs-fixer`; перед коммитом — `composer cs:check`.
- Тесты — `composer test`, статический анализ — `composer stan`, всё вместе — `composer check`.
- Работа ведётся по gitflow: `future/*` → `dev` (merge `--no-ff`), `master` — только через релиз.
