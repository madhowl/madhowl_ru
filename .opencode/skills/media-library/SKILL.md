---
name: Media Library
description: Работа с медиатекой mvc-2026: загрузка, превью, корзина, метаданные, ссылки и лимиты.
---

## Ключевые места

- Сервисы: `MediaManagerService`, `MediaThumbnailService`, `MediaMetadataService`, `MediaTrashService`,
  `MediaReferenceService`, `ImageOptimizationService`.
- HTTP: `AdminMediaController`, `public/assets/js/media-manager.js`, `templates/pages/admin/media/`.
- Хранилища: `public/uploads/editor/`, `public/images/posts/`, `public/uploads/thumbs/`,
  `storage/trash/`, `storage/media-meta/`.
- Ops-команда очистки корзины: `bin/cleanup-media-trash.php` (сначала `--dry-run`).

## Инварианты

- Ссылки на файлы ищутся в статьях, страницах, книгах, главах и метаданных, включая мягко удалённые записи.
- Удаление используемого файла блокируется; переименование/перемещение обновляет ссылки и метаданные.
- Превью — WebP 480/960 (`@2x`) с `?v=<mtime>`; удаление оригинала/папки удаляет превью.
- Корзина хранит `meta.json`/`thumb.webp`, восстанавливает с суффиксом `-restored-N`, TTL 7 дней.
- Лимиты массовых операций: перемещение 50, удаление 100; превышение → 422.
- Все AJAX-запросы передачи CSRF-токена используют заголовок `X-CSRF-Token`.
- Опасные действия в `media-manager.js` вызывают `window.adminConfirm()`.

## Проверка

- Точечно: `composer test:one -- tests/MediaHttpTest.php` и профильные `tests/Media*Test.php`.
- JS/CSS: `composer frontend:check`; архитектурные инварианты: `composer test:one -- tests/ArchitectureTest.php`.
- UI-сценарии — через skill `ui-verify` (загрузка, поиск, сортировка, корзина, ошибки).
- `composer check:quiet`; обновить `docs/admin.md`/`docs/database.md` при изменении контрактов.
