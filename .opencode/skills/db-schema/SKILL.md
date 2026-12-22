---
name: DB Schema
description: Изменение схемы БД, миграции без Laravel, совместимость MySQL 8 и SQLite, репозитории и тесты mvc-2026.
---

## Правила

- Единый источник схемы — `sql/create.sql`; тестовые данные — `sql/seed_*.sql` (не читать тяжёлые сиды без нужды).
- Изменение схемы должно работать и в MySQL 8, и в SQLite (`foreign_key_constraints = true`).
- Для существующей БД обновление выполняется через `php bin/db-init.php` без `--fresh`; локальный SQLite —
  через `--driver=sqlite --database=/tmp/blog.sqlite`.
- В контроллерах и сервисах запрещён сырой SQL: запросы только через репозитории и Eloquent.
- В моделях перечислять поля в `$fillable`; `$guarded = []` запрещён.
- Даты — через `Illuminate\Support\Carbon` / `DateTimeInterface`.
- Избегать N+1: eager loading, `CategoryRepository::getTree()`, `CategoryService::attachCategoryDataToArticles()`.

## Проверка

1. Обновить `sql/create.sql` и при необходимости существующие `bin/db-init.php`-совместимые изменения.
2. Добавить/обновить `tests/SqliteSchemaTest.php` и тест репозитория (`tests/*RepositoryTest.php`).
3. `composer test:one -- tests/SqliteSchemaTest.php`
4. `composer check:quiet`
5. Обновить `docs/database.md`; при новых таблицах/полях — профильные `docs/*.md`.

Перед написанием сложных запросов проверять индексы и внешние ключи через MySQL MCP (`SHOW CREATE TABLE`,
`EXPLAIN`), не выгружая данные таблиц.
