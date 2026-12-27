# Релиз 1.0.0

Дата: 27.12.2026. Ветка подготовки: `future/release-1.0` от `dev`.

## Объём релиза

Первый стабильный релиз `mvc-2026`:

- публичный блог: статьи, категории, теги, статические страницы, поиск, RSS, SEO и книги с главами;
- админка: дашборд, контент, медиатека, авторы и роли, настройки, редиректы и журнал 404,
  ревизии, автосохранение, глобальный поиск и журнал действий;
- системный статус, журнал ошибок, резервное копирование из CLI и наблюдаемость дашборда
  (история проверок, уведомления и настраиваемые пороги);
- установщик `/install` и CLI, поддержка MySQL 8 и SQLite.

Новые миграции и таблицы в этом релизе не добавляются: схема соответствует `sql/create.sql` и
`App\Core\Schema`.

## Устранённые замечания перед выпуском

- добавлены `LICENSE` (MIT) и `CHANGELOG.md`;
- зафиксированы статусы планов в `docs/`, обновлены карта документации и `README.md`;
- дополнены списки прав на каталоги и требования к расширениям PHP;
- добавлен раздел о порядке выпуска в `docs/development.md`.

## Проверки

Перед слиянием в `master` и установкой тега выполняются:

```bash
composer check
composer validate --no-check-publish
composer audit:check
composer ui:smoke
git diff --check
```

Ожидаемый базовый результат на момент подготовки:

- `composer check`: Twig lint — 76 шаблонов, PHP CS Fixer без изменений, PHPStan без ошибок,
  PHPUnit — 482 теста, 3766 проверок;
- `composer validate --no-check-publish`: `composer.json` и lock-файл валидны;
- `composer audit:check`: уязвимостей не найдено;
- `composer ui:smoke`: 20 из 20 проверок Playwright;
- рабочее дерево чистое, без неотслеживаемых временных файлов.

## Порядок выпуска

1. Влить `future/release-1.0` в `dev` с `--no-ff` и удалить ветку подготовки.
2. На `dev` повторить полный набор проверок.
3. Влить `dev` в `master` с `--no-ff`:

   ```bash
   git switch master
   git merge --no-ff dev -m "Merge branch 'dev' for release v1.0.0"
   ```

4. Создать аннотированный тег:

   ```bash
   git tag -a v1.0.0 -m "Release v1.0.0"
   ```

5. Проверить совпадение деревьев `dev` и `master`, наличие тега и чистоту статуса, затем
   вернуться в `dev`.
6. При необходимости собрать архив исходников вне репозитория:

   ```bash
   git archive --format=tar.gz --prefix=mvc-2026-1.0.0/ \
     -o /tmp/mvc-2026-1.0.0.tar.gz v1.0.0
   sha256sum /tmp/mvc-2026-1.0.0.tar.gz > /tmp/mvc-2026-1.0.0.tar.gz.sha256
   ```

Удалённый репозиторий в проекте не настроен: публикация выполняется отдельно после добавления
remote (`git push origin dev master v1.0.0`).

## Развёртывание

- установка через `/install` или `php install/install.php`, после установки удалить `install/`;
- проверить `APP_DEBUG=false`, `APP_URL` с `https://`, `SESSION_SECURE=auto`/`1`,
  `TRUST_PROXY=0` без доверенного прокси и `HSTS_MAX_AGE=31536000` после проверки HTTPS;
- `chmod 600 .env`, обеспечить запись в `storage/` (включая `cache`, `logs`, `trash`, `backups`,
  `media-meta`), `public/images/posts/`, `public/uploads/editor/`, `public/uploads/thumbs/`;
- настроить cron: `bin/backup.php --quiet`, `bin/system-check.php --quiet`,
  `bin/cleanup-media-trash.php`, `bin/cleanup-admin-actions.php --days=90`;
- удалить кэш Twig из `/admin/system` после обновления файлов.

## Откат

Для первого релиза предыдущей стабильной версии нет. При необходимости откат выполняется
переключением на предыдущий коммит `master` и повторным развёртыванием; данные БД перед
обновлением сохраняются штатным `bin/backup.php`.
