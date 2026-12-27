# План: P0+P1, RSS, авторизация, админка, SQLite

> Исторический план. Пункт «Главная `/` остаётся `coming-soon`» уже неактуален: `/` отдаёт реальную
> главную страницу, заглушка доступна по `/coming-soon`.

Рабочий план внедрения. Ветка: `future/p0-p1-hardening`.

## Принятые решения

- Регистрации нет: только вход, пользователей создаёт консольная команда.
- Все авторизованные пользователи — авторы с доступом в `/admin`.
- Админка: дашборд + статьи + категории + теги.
- Статьи редактируются как HTML, обложка загружается файлом.
- Главная `/` остаётся `coming-soon`.
- RSS: HTML-страница `/rss` + XML-лента `/rss.xml`.
- SQLite — полноценный поддерживаемый вариант для разработки и тестов.
- Сайт по умолчанию: `MADHOWL`, автор `madhowl.ru`, соцсети пустые (заполняются в конфиге).

## 0. Подготовка репозитория

1. Не смешивать с текущими незакоммиченными изменениями:
   - 126 изменённых обложек оставить вне этапов, закоммитить/откатить отдельно после проверки;
   - правку `templates/layouts/base.html.twig` и папку `public/assets/vendors/bootstrap-icons` включить в P0, но почистить vendor: оставить только `bootstrap-icons.css` + `fonts/`, удалить SVG/JSON/TS-файлы;
   - `opencode.json` с паролем БД не коммитить, добавить в `.gitignore`;
   - `AGENTS.md` при необходимости закоммитить отдельно.
2. Работать по gitflow, последовательными ветками от `dev`.
3. В каждой ветке обновлять `docs/` и делать атомарные коммиты.

## 1. P0 — исправления

1. **Теги:** зарегистрировать `/tags/{slug}`, исправить ссылку в `templates/partials/sidebar-tags.html.twig`, оставить `/tag/{slug}` как 301-редирект. Проверить пагинацию тегов.
2. **Twig-контекст:** добавить `config/site.php` и глобальные переменные:
   `site`, `assets_base`, `year`, `nav`, `socials`, `footer_links`, `default_description`, `rss_url`, `current_user`, `csrf_token`.
   В `APP_DEBUG=true` включить `strict_variables`.
3. **Статика:** заменить CDN в admin/auth-шаблонах на локальные Bootstrap/Bootstrap Icons.
4. **Сайдбар категорий:** удалить дублирующий блок из `templates/partials/sidebar-categories.html.twig`.
5. **Dev-сервер:** добавить `public/router.php` и `.htaccess`, исправить quick start.
6. **Схема и обложки:** перенести `parent_id`/`sort_order`/индексы прямо в `sql/create.sql`; добавить `public/images/default-cover.jpg`; обновить сиды/доки.
7. **Стиль:** прогнать `php-cs-fixer fix` и закрепить `composer cs`.

## 2. SQLite и инициализация БД

1. Добавить `src/Core/Schema.php` с переносимым описанием таблиц через `Illuminate\Database\Schema\Blueprint`.
2. Добавить `bin/db-init.php`:
   - `--fresh`, `--seed=sql/seed_blog_data_deepseek.sql`;
   - создание схемы для MySQL и SQLite;
   - импорт сида в SQLite с преобразованием MySQL-экранирования `\n`;
   - для MySQL оставить документированный импорт через `mysql < sql/...`.
3. Исправить разрешение пути SQLite в `src/Core/Database.php`.
4. Добавить `.env.example` и расширить `.gitignore`.
5. Проверить `php bin/db-init.php --fresh --seed=...` на SQLite.

## 3. P1 — архитектура и производительность

1. Создать `AbstractController` и `AbstractFrontController`. Перевести на них `Home/Blog/Category/Post/Tag`; удалить `FrontService`.
2. Убрать N+1 категорий:
   - кэшировать `findAll()` на время запроса в `CategoryService`;
   - строить пути/URL и ID поддерева в памяти;
   - переписать `getDescendantIdsWithSelf()` без рекурсивных запросов;
   - добавить тест подсчёта SQL-запросов.
3. Вынести общую пагинацию `ArticleRepository` в приватный `paginate()`.
4. **Ошибки:** ловить `HttpExceptionInterface` и `Throwable`; страницы 403/404/405/429/500; логирование 500; исправить «ERROR 4004»; security-заголовки.
5. Twig: `cache` в `storage/cache/twig`, `debug/auto_reload` от `APP_DEBUG`.
6. Удалить мёртвый `/register`.

## 4. RSS

1. `RssController`: `GET /rss` — HTML, `GET /rss.xml` — RSS 2.0.
2. `ArticleRepository::findLatestPublished(int $limit)`.
3. Абсолютные ссылки через `APP_URL`.
4. `<link rel="alternate">`, ссылка в навигации.
5. Тест экранирования XML.

## 5. Авторизация

1. `Session`, `Csrf`, `AuthService`, `AuthMiddleware`, `CsrfMiddleware`.
2. Cookie: `HttpOnly`, `SameSite=Lax`, `Secure` при HTTPS; регенерация ID; уничтожение сессии.
3. Маршруты: `GET/POST /login`, `POST /logout`.
4. CSRF на всех POST-формах.
5. `password_verify()` + `password_needs_rehash()`; email в lowercase.
6. Ограничение попыток входа.
7. `bin/create-user.php` читает `ADMIN_NAME`, `ADMIN_EMAIL`, `ADMIN_PASSWORD`.
8. Навигация: «Войти» или «Панель».
9. Убрать «Запомнить меня».

## 6. Админка

Маршруты под `/admin` с `AuthMiddleware`:

- `GET /admin` — дашборд;
- `GET /admin/articles`, `GET /admin/articles/create`, `POST /admin/articles`,
  `GET /admin/articles/{id}/edit`, `POST /admin/articles/{id}`, `POST /admin/articles/{id}/delete`;
- аналогично `/admin/categories` и `/admin/tags`;
- `POST /admin/logout`.

Реализация:

1. `AbstractAdminController`: пользователь, `admin_nav`, flash, роль «Автор».
2. Дашборд: реальные счётчики, черновики, последние публикации, график публикаций за 14 дней.
3. Статьи: серверный список с поиском/фильтром/пагинацией; форма; авто-slug; валидация.
4. Обложки: `CoverUploadService`, jpg/png/webp, максимум 2 МБ, `finfo` + `getimagesize`,
   перекодирование GD в JPEG 1360×480, имя `{slug}-{id}.jpg`.
5. Категории: дерево, CRUD, защита от циклов через `CategoryService::save()`.
6. Теги: CRUD.
7. Переписать `dashboard.js`: убрать фейковые операции, оставить сайдбар и фильтры.
8. `/dashboard` → 301 на `/admin`.

## 7. Тесты, статика и документация

1. Добавить `phpunit/phpunit`, `phpstan/phpstan`; `ext-gd`, `ext-fileinfo`; scripts
   `lint`, `cs`, `test`, `stan`, `check`.
2. Тесты: `Page`/`PaginationPresenter`, `CategoryService`, `ArticleService`,
   `AuthService`, RSS XML, SQLite-инициализация.
3. PHPStan уровня 5–6.
4. Документация: `architecture.md`, `database.md`, `development.md`,
   `pagination.md`, `README.md`, новые `docs/auth.md`, `docs/admin.md`, `docs/rss.md`.

## Проверка перед завершением

- `composer validate --no-check-publish`
- `find src public bin tests -name '*.php' -exec php -l {} \;`
- `vendor/bin/php-cs-fixer fix --dry-run --diff`
- `vendor/bin/phpstan analyse`
- `vendor/bin/phpunit`
- Smoke на MySQL и SQLite: инициализация, публичные страницы, RSS, вход/выход,
  CSRF, редиректы, CRUD, загрузка обложки, 403/404/405/500.
- Playwright: навигация/футер, теги, админ-формы, мобильный сайдбар.

## Вне рамок

Открытая регистрация и роли, управление пользователями, комментарии, поиск по сайту,
sitemap/robots, счётчик просмотров, remember-me, Markdown, email-рассылка,
CSP с nonce, редизайн публичных страниц.
