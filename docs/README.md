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
| БД | MySQL (основная), SQLite (fallback) |
| Стиль кода | `friendsofphp/php-cs-fixer` (`@PER-CS`, strict types) |

## Карта документации

- [Архитектура](architecture.md) — слои приложения, DI, поток запроса.
- [База данных и модели](database.md) — Eloquent, Capsule, модели, отношения, casts.
- [Пагинация](pagination.md) — DTO `Page`, presenter, интеграция с Twig.
- [Разработка](development.md) — установка, команды, проверки, gitflow.

## Быстрый старт

```bash
composer install
cp .env.example .env   # если файла ещё нет — создайте .env по образцу ниже
php -S localhost:8000 -t public
```

Минимальный `.env`:

```dotenv
TEMPLATES_PATH=templates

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

- `sql/create.sql` — структура таблиц;
- `sql/seed_*.sql` — наборы демо-статей.

## Структура проекта

```
src/
├── bootstrap.php              # сборка контейнера и роутера
├── Controllers/               # HTTP-контроллеры
├── Core/
│   ├── Database.php           # инициализация Eloquent Capsule
│   └── Pagination/            # DTO Page и PaginationPresenter
├── Models/                    # Eloquent-модели
├── Repositories/              # доступ к данным
├── Services/                  # бизнес-логика
└── Views/                     # обёртки над Twig
templates/                     # Twig-шаблоны
sql/                           # схема и сиды
docs/                          # эта документация
```

## Соглашения

- **Модели не объявляются `final`** — Eloquent рассчитан на наследование и тестовые двойники.
- **Репозитории, сервисы и DTO — `final`** — слой логики не предполагает наследования.
- Все PHP-файлы начинаются с `declare(strict_types=1);`.
- Стиль кода проверяется `php-cs-fixer`; перед коммитом — `vendor/bin/php-cs-fixer fix`.
- Работа ведётся по gitflow: `future/*` → `dev` (merge `--no-ff`), `master` — только через релиз.
