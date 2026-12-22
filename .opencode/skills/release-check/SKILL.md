---
name: Release Check
description: Финальная проверка и Gitflow-завершение задачи mvc-2026: атомарные коммиты, проверки и merge --no-ff.
---

## Перед каждым коммитом

1. Убедиться, что ветка `future/<название>` создана от `dev`.
2. Проверить `git status --short`: не должно быть `.env`, `vendor/`, `*.sqlite`, `.php-cs-fixer.cache`,
   временных файлов.
3. Если установлен hook (`bash bin/install-git-hooks.sh`), pre-commit запускает `bin/check-fast.sh`
   для staged PHP-файлов.
4. Для ручной проверки: `composer check:quiet`; при ошибке смотреть полный лог из вывода.
5. Коммиты атомарные: отдельно логика/тест, отдельно шаблоны/JS, отдельно документация.
6. Обновить `docs/` в той же ветке, если добавлены маршруты, сервисы, методы репозиториев или UI-контракты.

## Завершение

```bash
composer check
composer validate --no-check-publish
git switch dev
git merge --no-ff future/<название> -m "Merge branch 'future/<название>' into dev"
git branch -d future/<название>
git status --short --branch
```

`composer check` включает `php -l`, Twig lint, PHP CS Fixer, PHPUnit и PHPStan. Не сливать при ошибках.
