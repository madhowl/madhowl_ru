---
name: Admin Feature
description: Добавление или изменение функций админки mvc-2026: маршрут, контроллер, сервис, репозиторий, Twig, PHPUnit и документация.
---

## Порядок работы

1. Создать ветку `future/<название>` от `dev`.
2. Изучить ближайший аналог в `src/Controllers/Admin`, `templates/pages/admin`, `tests/Admin*HttpTest.php`.
3. Проверить актуальные сигнатуры `league/route`, `illuminate/database` и `twig/twig` через Context7,
   не копируя документацию целиком.
4. Соблюдать слои: `Controller → Service → Repository → Model`; без сырого SQL в контроллерах и сервисах.
5. Регистрировать зависимости явно в `src/bootstrap.php`; статичные маршруты выше `{slug}`/`{path}`.
6. Для опасных действий использовать общий `window.adminConfirm()` или `data-confirm`, не `window.confirm()`
   напрямую. Flash-тип `error` нормализуется в `alert-danger` в `templates/partials/flash.html.twig`.
7. Списки: сохранять `per_page=10|20|50` и сортировку в URL и ссылках пагинации; подписи чекбоксов и
   live-счётчик массового выбора обязательны.
8. Добавить PHPUnit HTTP-тест (обычно в существующий `tests/Admin*HttpTest.php`).
9. Обновить `docs/admin.md`, а при изменении архитектуры/маршрутов/JS — `docs/architecture.md`.
10. Запустить `composer check:quiet`; перед merge — полный `composer check`.

## Быстрые команды

- Один тест: `composer test:one -- tests/AdminDashboardHttpTest.php`
- Проверка изменённых PHP-файлов: `bash bin/check-fast.sh <files...>`
- Шаблоны: `composer twig:lint`
- Полный набор без шума: `composer check:quiet`

Подробности: `docs/admin.md`, `docs/architecture.md`, `docs/development.md`.
