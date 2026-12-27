---
name: UI Verify
description: Быстрая проверка UI и доступности mvc-2026 через Playwright MCP и временную SQLite-БД с компактным выводом.
---

## Стенд

Временные файлы — только в `/tmp/opencode/`, не в репозитории.

```bash
mkdir -p /tmp/opencode
rm -f /tmp/opencode/ui-smoke.sqlite
php bin/db-init.php --driver=sqlite --database=/tmp/opencode/ui-smoke.sqlite --fresh \
    --seed=sql/seed_blog_data_deepseek.sql
php bin/create-user.php --driver=sqlite --database=/tmp/opencode/ui-smoke.sqlite \
    --email=admin@example.com --password='Vj7#mQ2pLx9a'
DB_CONNECTION=sqlite DB_DATABASE=/tmp/opencode/ui-smoke.sqlite \
    php -S 127.0.0.1:8766 -t public public/router.php
```

После проверки остановить сервер по PID и удалить временную БД.

## Правила Playwright MCP

- Готовый автоматический смоук: `composer ui:smoke` (временная SQLite, компактный JSON; требует один раз
  `npm install` и `npx playwright install chromium`).
- Для ручного исследования: `composer dev` поднимает чистую временную SQLite-БД с сидом и админом, не
  затрагивая `.env`.
- Не запрашивать полный accessibility snapshot и скриншоты на каждом шаге.
- Использовать `browser_evaluate` и возвращать короткий JSON: `{ok, url, counts, classes, colors}`.
- Скриншот — только при визуальном дефекте.
- Проверять: быстрые действия, flash (`role`, `aria-live`, класс), `per_page`/сортировку в URL, клавиатурный
  bulk-выбор (`Space`, `Shift+Space`, стрелки), `:focus-visible`, контраст тёмной/светлой темы, наличие
  `window.adminConfirm`.

## Регрессии

PHPUnit HTTP-тесты — основной контур (`composer test:one -- tests/Admin*HttpTest.php`). Playwright —
исследование и финальная проверка перед merge. При правках JS/CSS обновлять `docs/admin.md`.
