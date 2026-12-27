# Разработка

## Требования

- PHP 8.3+ с расширениями `pdo`, `pdo_mysql` (и/или `pdo_sqlite`), `dom`, `gd`, `fileinfo`, `mbstring`,
  `session`, `json`, `zip`.
- Composer 2.
- MySQL 8 (основная БД) или SQLite (локальная разработка и тесты).
- Node.js + npm — для проверки JS/CSS через Biome и Playwright UX-смоука (необязательно для запуска приложения).

## Установка

Для локальной разработки удобнее команды ниже. Для shared-хостинга есть пошаговый мастер — см.
[installation.md](installation.md).

```bash
composer install
cp .env.example .env

# Инструменты фронтенда (Biome) и Playwright UX-смоук
PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 npm install
npx playwright install chromium
```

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
```

Для локальной разработки этого достаточно. Боевые значения безопасности:

```dotenv
APP_DEBUG=false
APP_URL=https://example.com

# auto — Secure при HTTPS; 1/0 — принудительно
SESSION_SECURE=auto
# 1 — только за доверенным reverse proxy
TRUST_PROXY=0
# HSTS в секундах; 0 — не отправлять
HSTS_MAX_AGE=31536000
# CDN/отдельный домен для статики, необязательно
ASSETS_BASE=
# Логи приложения и срок их хранения в днях (1–365)
LOG_DIR=storage/logs
LOG_RETENTION_DAYS=14
```

`HSTS_MAX_AGE` включайте только после стабильной работы HTTPS. Полный чек-лист — в [security.md](security.md).

Для SQLite замените блок БД:

```dotenv
DB_CONNECTION=sqlite
DB_DATABASE=/storage/database.sqlite
```

Команды инициализации и создания пользователя должны использовать ту же БД, что указана в `.env`.

### SQLite

```bash
# файл и каталог создаются автоматически
php bin/db-init.php --driver=sqlite --database=/storage/database.sqlite --fresh \
    --seed=sql/seed_blog_data_deepseek.sql

php bin/create-user.php --email=admin@example.com --password='Vj7#mQ2pLx9a'
```

### MySQL

```bash
php bin/db-init.php --driver=mysql
mysql -u admin -p blog-2026 < sql/seed_blog_data_deepseek.sql

php bin/create-user.php --email=admin@example.com --password='Vj7#mQ2pLx9a'
```

Пароль проверяется `App\Security\PasswordPolicy`: 12+ символов, буква и цифра, без частей email/имени и
распространённых сочетаний. `ADMIN_PASSWORD` в `.env` лучше не хранить: передавайте `--password` или используйте
переменную окружения только на время команды.

## Запуск

```bash
php -S localhost:8000 -t public public/router.php
```

Для локальной разработки на временной SQLite-БД удобнее:

```bash
composer dev
# или с опциями:
bash bin/dev-server.sh --port=8000 --database=/tmp/mvc-2026-dev.sqlite --reset
```

`bin/dev-server.sh` при первом запуске или с `--reset` создаёт SQLite-БД, импортирует сид
`sql/seed_blog_data_deepseek.sql` (отключается `--no-seed`) и создаёт администратора
`admin@example.com` / `Vj7#mQ2pLx9a` (переопределяется `ADMIN_EMAIL`, `ADMIN_PASSWORD`, `DEV_DB`, `DEV_PORT`,
`DEV_SEED`). Затем запускает PHP-сервер на `127.0.0.1` с `DB_CONNECTION=sqlite` и `DB_DATABASE` из `/tmp`,
не затрагивая `.env` и основную БД.

`public/router.php` отдаёт существующие статические файлы и передаёт остальные запросы в `public/index.php`.

Для Apache поддерживаются два варианта:

1. **docroot = `public/`** — используется `public/.htaccess`; это рекомендуемая схема.
2. **docroot = корень проекта** — используется корневой `.htaccess`: он направляет запросы в `public/index.php`,
   отдаёт статику из `public/` и запрещает доступ к `src`, `storage`, `.env`, `composer.*`, `bin`, `tests`,
   `vendor` и другим служебным файлам.

Каталоги `public/uploads/` и `public/images/` содержат собственные `.htaccess` с запретом исполнения PHP.
`bin/create-user.php` и `bin/db-init.php` работают только в CLI и отвечают 404 при запуске через веб-сервер.
На боевом хостинге выставьте `chmod 600 .env`.

## Команды

| Задача                       | Команда                                                                   |
|------------------------------|---------------------------------------------------------------------------|
| Установка зависимостей       | `composer install`                                                        |
| Установка JS-инструментов    | `PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 npm install` + `npx playwright install chromium` |
| Проверка `composer.json`     | `composer validate --no-check-publish`                                    |
| Синтаксис PHP                | `find src public bin install config tests -name '*.php' -exec php -l {} \;` |
| Стиль кода                   | `composer cs` или `vendor/bin/php-cs-fixer fix`                           |
| Проверка стиля без изменений | `composer cs:check` или `vendor/bin/php-cs-fixer fix --dry-run --diff`    |
| Тесты                        | `composer test` или `vendor/bin/phpunit`                                  |
| Один тест                    | `composer test:one -- tests/AdminDashboardHttpTest.php`                    |
| Синтаксис Twig               | `composer twig:lint`                                                      |
| JS/CSS (Biome)               | `composer frontend:check`                                                 |
| Статический анализ           | `composer stan` или `vendor/bin/phpstan analyse`                          |
| Аудит зависимостей           | `composer audit` или `composer audit:check`                               |
| Все проверки                 | `composer check`                                                          |
| Все проверки кратко          | `composer check:quiet`                                                    |
| Быстрая проверка изменённых PHP/JS/CSS | `composer check:fast` или `bash bin/check-fast.sh <files...>`     |
| Включить git hooks           | `bash bin/install-git-hooks.sh`                                           |
| Локальный дев-сервер         | `composer dev` или `bash bin/dev-server.sh [--port=8000] [--reset]`       |
| Playwright UX-смоук          | `composer ui:smoke`                                                       |
| Инициализация SQLite         | `php bin/db-init.php --driver=sqlite --database=/tmp/blog.sqlite --fresh` |
| Демо-данные                  | `php bin/db-init.php --driver=sqlite --database=/tmp/blog.sqlite --seed=sql/seed_blog_data_deepseek.sql` |
| Первый администратор         | `php bin/create-user.php --email=admin@example.com --password='Vj7#mQ2pLx9a'` |
| Редактор                     | `php bin/create-user.php --email=editor@example.com --password='Vj7#mQ2pLx9a' --role=editor` |
| Ключ установщика             | `php bin/install-key.php`                                                 |
| Мастер установки             | `php install/install.php`                                                 |
| Аудит HTML статей, страниц и глав | `php bin/sanitize-content.php --dry-run`                              |
| Очистка HTML статей, страниц и глав | `php bin/sanitize-content.php --apply`                              |
| Очистка корзины медиатеки    | `php bin/cleanup-media-trash.php --dry-run` / без флага — удалить просроченные |
| Очистка журнала действий     | `php bin/cleanup-admin-actions.php --days=90 --dry-run` / без `--dry-run` — удалить старые |
| Резервная копия               | `php bin/backup.php --output=storage/backups --keep=7`                    |
| Системная проверка            | `php bin/system-check.php --dry-run` / без `--dry-run` — записать снимок в историю |
| Пересборка автозагрузки      | `composer dump-autoload`                                                  |

## Инструменты и ускорение разработки

- **Pre-commit hook**: `bash bin/install-git-hooks.sh` задаёт `core.hooksPath=.githooks`. Перед коммитом
  `.githooks/pre-commit` запускает `bin/check-fast.sh` только для staged PHP/JS/CSS-файлов: `php -l`,
  `php-cs-fixer --path-mode=intersection`, PHPStan по изменённым файлам `src/` и Biome по изменённым JS/CSS.
  Перед push `.githooks/pre-push` запускает `composer check:quiet` и `composer validate --no-check-publish`
  (пропуск для отладки: `SKIP_PRE_PUSH=1 git push`). Полный `composer check` всё равно выполняется перед merge.
- **Тихие проверки**: `composer check:quiet` запускает полный набор (`php -l`, Twig lint, Biome, CS Fixer,
  PHPUnit, PHPStan), сохраняет вывод в временный лог и печатает одну итоговую строку. При ошибке показывает хвост
  лога и путь к полному файлу.
- **Frontend**: `composer frontend:check` проверяет `public/assets/js/**/*.js` и `public/assets/css/**/*.css`
  через Biome (`biome.json`, форматтер и шумные правила отключены, синтаксис и значимые lint-правила активны).
  Если `node_modules` не установлен, скрипт делает fallback-проверку синтаксиса JS через `node --check` и
  предупреждает об этом.
- **Аудит зависимостей**: `composer audit` / `composer audit:check` — проверка известных уязвимостей;
  выполнять перед релизом и при обновлении зависимостей (требует сети или кеша Composer).
- **Архитектурные тесты**: `tests/ArchitectureTest.php` проверяет `declare(strict_types=1)`, `final` для
  сервисов/репозиториев/контроллеров/DTO, отсутствие `final` у моделей, запрет `$guarded = []`, сырого SQL в
  контроллерах/сервисах и `window.confirm()` вне `confirm-actions.js`, а также ARIA-контракт flash-сообщений.
- **Дев-сервер**: `composer dev` создаёт временную SQLite в `/tmp` (сид + администратор) и запускает PHP-сервер,
  не изменяя `.env`; `--reset` пересоздаёт БД, `--no-seed` пропускает сид. Тест CLI-опций —
  `DevServerCommandTest`.
- **Один тест**: `composer test:one -- tests/AdminDashboardHttpTest.php`.
- **Twig**: `composer twig:lint` разбирает все `templates/**/*.twig` через `Twig\Environment::tokenize()/parse()`
  без поднятия HTTP-сервера. Можно указать каталог: `php bin/lint-twig.php path/to/templates`.
- **Project-skills**: `.opencode/skills/{admin-feature,db-schema,media-library,ui-verify,release-check}/SKILL.md`
  подхватываются OpenCode автоматически; агент загружает нужный skill через `skill` вместо чтения всей
  документации. В локальном `opencode.json` (gitignored) для PHP можно включить `"lsp": true`
  (PHP Intelephense встроен в OpenCode).
- **Поиск**: `.ignore` исключает из `rg` тяжёлые SQL-сиды, `public/assets/vendors/`, кеши и lock-файлы;
  `sql/create.sql` остаётся доступным для поиска.
- **Playwright UX-смоук**: `composer ui:smoke` поднимает временную SQLite-БД в `/tmp`, PHP-сервер на порту
  `8766` (`UI_PORT`), выполняет сценарий `tools/ui-smoke.mjs` (вход в админку, быстрые действия, сгруппированные
  карточки и виджеты дашборда, расширенная системная сводка и форма очистки кэша Twig, блок динамики системных
  проверок с пустым состоянием, уведомления наблюдаемости и индикатор `#systemHealthIndicator`, счётчик «Требует
  внимания» в сайдбаре/шапке и кнопка «Обновить сводку» медиатеки, действия блока «Требует
  внимания», `focus-visible`, `per_page`/сортировка в URL и пагинации, клавиатурный bulk-выбор,
  `data-confirm`, доступный flash, `window.adminConfirm` и порядок скриптов медиатеки, якорь загрузки и открытие
  медиатеки по URL `scope=covers&unused=1` и `tab=trash`, фильтр и пагинация журнала действий, а также вход
  редактором: скрытие admin-only пунктов меню, админских виджетов дашборда, динамики/уведомлений наблюдаемости и
  счётчика «Требует внимания» без проблем, ответ `403` на `/admin/users`,
  `/admin/redirects`, `/admin/settings`, `/admin/system`, `/admin/audit` и список статей с бейджем «Чужой материал»
  без чекбоксов массовых действий) и печатает компактный JSON.
  Требуется Node.js и однократная подготовка:
  ```bash
  PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 npm install
  npx playwright install chromium
  ```
  Для существующего Chromium можно задать `PLAYWRIGHT_CHROMIUM_EXECUTABLE=/path/to/chrome-headless-shell`.
- **MCP**: Context7 — точечные запросы по API; MySQL MCP — только схема/индексы/`EXPLAIN` и точечные выборки;
  Playwright MCP — исследование UI с компактным `browser_evaluate`-JSON вместо полных snapshot. Временные
  скрипты и БД — только в `/tmp`.

## Соглашения по коду

- `declare(strict_types=1);` в каждом PHP-файле.
- PSR-4: `App\` → `src/`.
- Модели — **без** `final`; репозитории, сервисы, DTO — `final`.
- Не добавлять ручной SQL в контроллеры/сервисы — только через репозитории/Eloquent.
- Не использовать `$guarded = []`; перечислять поля в `$fillable`.
- Даты — через Carbon/`DateTimeInterface`.

## Smoke-проверки

Временные скрипты запускайте из `/tmp`, не коммитьте их.

### Eloquent/CRUD

```php
require __DIR__ . '/vendor/autoload.php';

$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

$capsule = App\Core\Database::boot(__DIR__);

$repo = new App\Repositories\ArticleRepository();
echo $repo->countPublished();

$article = $repo->findPublishedBySlug('generatory-i-operator-yield-5');
echo $article->author->name;
echo $article->categories->count();
```

### Вложенность категорий

- Создание корневой и дочерних категорий с разным `sort_order`, проверка сортировки и сборки дерева через
  `CategoryRepository::getTree()`.
- Поиск категории по иерархическому пути `CategoryRepository::findByPath('parent/child')` и генерация URL через
  `CategoryService::buildUrl()`.
- Попытка назначить категории её же ID или одного из её потомков в `parent_id` через `CategoryService::save()` —
  ожидается `DomainException`.
- Удаление родительской категории — у дочерних `parent_id` сбрасывается в `null` (`ON DELETE SET NULL`).
- Открытие вложенных URL `/categories/php`, `/categories/php/laravel`, `/categories/php/laravel/eloquent` — корректный
  рендер хлебных крошек, списка подкатегорий, пагинации и дерева в сайдбаре (`partials/sidebar-categories.html.twig`).
- Запрос несуществующего пути `/categories/php/unknown` — возврат страницы `404` (`front/pages/page-404.html.twig`).

### Главная, SEO и карта сайта

- `GET /` — 200: hero, статистика, свежие статьи, рубрики, блок автора и теги; пункт «Главная» активен.
- `GET /coming-soon` — 200, прежняя заглушка сохранена.
- В `<head>` главной, блога, категории, тега, статьи, карточки книги и главы есть `canonical`, `og:*`,
  `twitter:*` и `application/ld+json`; у статьи присутствует схема `Article`, у книги — `Book`, у главы —
  `Chapter`, у лент и карточек — `BreadcrumbList`.
- `GET /blog?page=2` — canonical содержит `?page=2`.
- `GET /sitemap.xml` — валидный XML; включает `/`, `/blog`, `/books`, `/rss`, опубликованные статьи, книги и
  их главы, категории, теги и статические страницы `/pages/{slug}`, но не содержит черновиков, архива,
  запланированных и мягко удалённых книг/глав.
- `GET /robots.txt` — закрывает `/admin`, `/login`, `/coming-soon`, `/install` и содержит абсолютный `Sitemap:`.
- Клик по обложке карточки ведёт на `/post/{slug}`.
- Футер: кнопка «RSS-лента» ведёт на `/rss.xml`, «Все выпуски» — на `/rss`; формы email-подписки нет.

### Книги и учебники

- `GET /books` — каталог опубликованных книг и учебников с пагинацией по 9 и фильтром `?type=book|textbook`;
  пункт «Книги» активен в меню и присутствует в футере.
- `GET /books/{slug}` — карточка книги: обложка 600×900 (или `images/default-cover.jpg`), тип, автор,
  подзаголовок, аннотация, оглавление и кнопка «Читать с первой главы».
- `GET /books/{bookSlug}/chapters/{chapterSlug}` — глава: HTML-контент, хлебные крошки, активная глава в
  оглавлении, навигация «Предыдущая/Следующая глава»; подключены `prism-line-numbers.min.css`, `prism-theme.css`,
  `prism-bundle.min.js`, `prism-line-numbers.min.js`, `prism-article.js` и `article.js`.
- Черновик, архив, книга/глава с будущей `published_at`, мягко удалённая книга/глава и несуществующий slug
  отдают 404.
- В `sitemap.xml` книга и её главы присутствуют с `lastmod`; черновик, архив, запланированная и удалённая —
  отсутствуют.
- В `/search` находятся статьи, книги и главы по опубликованным материалам; черновики и корзина исключены,
  сниппеты подсвечиваются `<mark>` без `|raw`, у главы показано название книги.
- `/rss` и `/rss.xml` содержат опубликованные книги и главы вместе со статьями (лимит 20, сортировка по дате).
- Админка: `/admin/books` — список с поиском, фильтрами `type`, `status`, вкладкой корзины; создать книгу без
  глав → публикация запрещена → добавить главу → опубликовать. Мягко удалить книгу/главу → восстановить (при
  конфликте slug появляется суффикс) → удалить окончательно. В корзине книг и глав работают `data-confirm`.
- Обложка книги: загрузка JPEG/PNG/WebP до 2 МБ даёт JPEG 600×900 до 512 КБ в `public/images/posts/books/`;
  замена/удаление сгенерированного файла удаляет его только при отсутствии ссылок, файл из медиатеки не
  удаляется. Медиатека считает использование в `books.cover_path` и `book_chapters.content` (включая корзину),
  переименование/перемещение обновляет ссылки, удаление используемого файла блокируется сообщением о количестве
  материалов.
- Повторная очистка: `php bin/sanitize-content.php --dry-run` показывает ID глав (включая `(в корзине)`),
  `--apply` очищает контент статей, страниц и глав без изменения `updated_at`.

### Подсветка кода

- `GET /post/{slug}` — 200; в `<head>` подключены `prism-line-numbers.min.css` и `prism-theme.css`, в конце
  страницы — `prism-bundle.min.js`, `prism-line-numbers.min.js` и `prism-article.js`.
- У блоков кода есть `.token`, `.line-numbers-rows` и кнопка `.code-copy`; количество номеров строк совпадает
  с количеством строк кода.
- Кнопка копирования кладёт в буфер только текст `<code>` (без номеров строк), состояния «Скопировано» /
  «Не удалось» возвращаются через 2 секунды.
- Светлая и тёмная темы: фон блока остаётся `#282A36`, рамка идёт от `--border`; на мобильной ширине страница
  не скроллится горизонтально, длинные строки прокручиваются внутри `<pre>`.
- Старая разметка `<pre><code class="language-*">` и класс известного языка без префикса (`class="sql"`)
  подсвечиваются; `language-text` не создаёт токенов и ошибок в консоли.
- На `/` и `/blog` скрипты Prism и `prism-theme.css` не подключаются.
- В админке TinyMCE: кнопка «Добавить/Изменить пример кода», полный список языков из `codeSampleLanguages`,
  подсветка в iframe. `tinymce.get('content').getContent()` возвращает
  `<pre class="language-*"><code>…</code></pre>`; старый блок после открытия формы нормализуется.
- Пересборка Prism — по инструкции `public/assets/vendors/prismjs/README.md`.

### Пагинация

Проверьте сценарии из [pagination.md](pagination.md#проверка):

- пустая выборка (`total = 0`);
- первая/средняя/последняя страницы;
- `page = 0`, `page = -5`, `page = 9999`;
- корректность `from`/`to`;
- наличие `dots`;
- рендер `partials/pagination.html.twig`.

### SQLite

Инициализация и сид:

```bash
php bin/db-init.php --driver=sqlite --database=/tmp/blog.sqlite --fresh \
    --seed=sql/seed_blog_data_deepseek.sql
```

Убедитесь, что CRUD, связи, `ON DELETE SET NULL` для категорий и каскадное удаление pivot-записей работают.
Для запуска приложения на этой БД задайте переменные окружения перед `php -S`:

```bash
DB_CONNECTION=sqlite DB_DATABASE=/tmp/blog.sqlite php -S localhost:8000 -t public public/router.php
```

### Авторизация и админка

- `GET /login` — форма; неверный пароль даёт 422 без раскрытия причины.
- 5 неудачных попыток блокируют вход на 15 минут; блокировка переживает сброс cookie (файловый throttling),
  `POST /login` отвечает 429 с `Retry-After`. После успешного входа счётчик `email + IP` очищается.
- `GET /robots.txt` закрывает `/admin`, `/login`, `/coming-soon`, `/install`.
- Ответы содержат CSP с nonce, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`,
  `Permissions-Policy`; при HTTPS и `HSTS_MAX_AGE>0` — `Strict-Transport-Security`.
- HTML статьи, страницы и главы книги очищаются при сохранении: `<script>` и inline-обработчики не должны
  попадать в БД.
- Неавторизованный `GET /admin` → 302 на `/login?redirect=%2Fadmin`.
- `POST` без `_token` → 403.
- Вход, выход, CRUD статей/книг/глав/категорий/тегов и загрузка обложки проверяются с включёнными cookies.
- `GET /admin/media` — страница медиатеки (query-параметры `scope=covers|editor`, `unused=1`, `tab=trash` и якорь
  `#upload` читает `media-manager.js`); `GET /admin/media/items?scope=covers|editor&path=&q=&sort=date|name|size&dir=asc|desc&page=&per_page=` — JSON-список с `page`, `total`, `has_more`, `thumb_url` и `usages`; `POST /admin/media/upload`
  с заголовком `X-CSRF-Token` — загрузка файла в текущую папку. Управление папками и удаление файлов используют
  `POST /admin/media/delete` и `/admin/media/folders*`, переименование и перемещение файлов — `/admin/media/rename`
  и `/admin/media/move`; `POST /admin/media/summary/refresh` (с `_token`) принудительно сбрасывает кэш сводки
  медиатеки и возвращает на `/admin#media-library` с flash-сообщением, а операции медиатеки и мутации материалов
  инвалидируют этот кэш. Каталоги `public/images/posts/`, `public/uploads/editor/` и `public/uploads/thumbs/`
  должны быть доступны на запись.
- Превью: открыть медиатеку, убедиться, что карточки грузят `.webp` из `/uploads/thumbs/…` с `?v=<mtime>` и
  `srcset` на `*@2x.webp` (480 и 960 px), догрузить вторую страницу кнопкой «Показать ещё», проверить
  поиск/сортировку и фильтр «Только неиспользуемые». После удаления файла или папки соответствующий каталог в
  `public/uploads/thumbs/` не должен оставаться. Если обновить mtime оригинала (`touch`), превью должно
  перегенерироваться; на Apache/nginx каталог `/uploads/thumbs/` отдаётся с `Cache-Control: immutable`.
- В форме статьи TinyMCE 8 загружается локально из `/assets/vendors/tinymce/` (без CDN); выбор обложки и вставка
  изображений работают через модалку медиатеки.
- Корзина: удалить файл, открыть вкладку «Корзина», проверить превью и срок хранения, восстановить файл (при
  конфликте имени должен появиться суффикс `-restored-1`), затем удалить навсегда/очистить корзину. Каталог
  `storage/trash/` должен быть доступен на запись; `php bin/cleanup-media-trash.php --dry-run` показывает
  просроченные записи старше 7 дней.
- Массовые операции: выделить чекбоксами несколько файлов, переместить их в папку и удалить массово; проверить
  отчёт `{moved|deleted, skipped, failed}` и ответ `422` при превышении лимитов 50 (перемещение) и 100 (удаление).
- Метаданные: открыть карточку файла, задать alt-текст и подпись, сохранить, переименовать/переместить файл,
  удалить в корзину и восстановить — значения должны сохраниться; каталог `storage/media-meta/` доступен на запись.
- Оптимизация загрузок: загрузить крупное PNG больше 1 МБ — файл должен сохраниться как `.webp` весом до 1 МБ,
  статус покажет исходный и итоговый вес; обложка больше 2 МБ и изображение статьи больше 5 МБ должны получить 422.
- Планирование и предпросмотр: создать статью со статусом «Опубликовано» и датой в будущем — в списке должен
  появиться бейдж «Запланирована» и фильтр `?status=scheduled`, на сайте `/post/{slug}` статья ещё недоступна;
  открыть предпросмотр (баннер и `noindex`), затем «Опубликовать» и «Снять с публикации» с возвратом к списку.
- Страницы и настройки: в `/admin/pages` создать страницу с `show_in_footer`, проверить `/pages/{slug}`, ссылку
  в футере, `sitemap.xml` и санитайзер HTML; в `/admin/settings` сохранить контакты, соцсети и название сайта —
  проверить футер/сайдбар, `<title>` и фолбэк на `config/site.php` после очистки полей. Для существующей БД
  предварительно выполнить `php bin/db-init.php` без `--fresh`, чтобы добавить таблицы `pages`, `settings`,
  `books` и `book_chapters`.
- История версий: в форме статьи, книги или главы сохранить материал дважды с разными заголовком/текстом, открыть
  «История версий», посмотреть старую версию и восстановить её — поля заменятся, а в истории появится новая
  версия; при удалённом файле обложки должно появиться предупреждение.
- Очистка контента: `php bin/sanitize-content.php --dry-run` показывает ID статей, страниц и глав (включая
  `(в корзине)`) с опасной разметкой, `--apply` перезаписывает только изменённые записи без изменения
  `updated_at`; повторный `--dry-run` должен сообщить об отсутствии опасной разметки.
- Редиректы и 404: в `/admin/redirects` создать правило `/old-page` → `/new-page` (301) и убедиться, что
  `GET /old-page` отвечает `301` с `Location: /new-page` и увеличивает `hits`, а живой маршрут (например `/login`)
  не перехватывается даже при наличии правила. Запросить несуществующий `/missing-page?secret=1` и открыть
  вкладку «Журнал 404»: путь сохранён без query-строки, `hits` растёт при повторных `GET`/`HEAD`, статика
  (`/assets/…`, `/missing.pdf`) не журналируется, ссылка «Создать редирект» открывает форму с заполненным путём.
  Проверить отклонение дублей, петель, пути с `..`/`//`/query и внешнего URL не `http(s)`; `POST` и `/admin/media/*`
  не обрабатываются редиректом. Для существующей БД предварительно добавить таблицы `redirects` и
  `not_found_logs` командой `php bin/db-init.php` без `--fresh`.
- UX и доступность: на `/admin` проверить быстрые действия (новая статья/книга/страница), в опасных действиях —
  отмену и подтверждение общего `data-confirm`, flash-сообщения (`error` → `alert-danger`, контейнер
  `aria-live="polite"`), сохранение `per_page=10|20|50` и сортировки в URL/пагинации, клавиатурный массовый выбор
  (`Space`, `Shift+Space`, стрелки, `Home`/`End`) и видимый `:focus-visible` в основной области и сайдбаре.
  Переключить светлую/тёмную тему и убедиться в контрасте текста и статусов (включая тёмную `--danger`).

Подробнее: [Установка](installation.md), [Авторизация](auth.md), [Админка](admin.md), [Книги и учебники](books.md),
[RSS](rss.md), [Подсветка кода](code-highlighting.md), [Безопасность](security.md).

## Gitflow

- Основная ветка разработки — `dev`.
- Фичи — в ветках `future/<название>` от `dev`.
- Завершение фичи: merge в `dev` с `--no-ff`:

```bash
git switch dev
git merge --no-ff future/<название> -m "Merge branch 'future/<название>' into dev"
```

- `master` обновляется только через релизный merge из `dev`.
- Коммиты — осмысленные, по одному логическому изменению.

## Релиз

Порядок выпуска версии и актуальный чек-лист зафиксированы в [release-1.0.md](release-1.0.md).
Общая схема для очередного релиза:

```bash
# на ветке future/release-<версия> и после merge в dev
composer check
composer validate --no-check-publish
composer audit:check
composer ui:smoke

git switch master
git merge --no-ff dev -m "Merge branch 'dev' for release v1.0.0"
git tag -a v1.0.0 -m "Release v1.0.0"
git switch dev
```

После merge деревья `dev` и `master` должны совпадать. Архив исходников собирается командой
`git archive` вне рабочего каталога репозитория (например, в `/tmp`); удалённый репозиторий
публикуется отдельно после настройки `origin`.

## Тесты

Тесты используют PHPUnit и SQLite `:memory:`; внешняя БД для них не нужна.

```bash
composer test
```

- `PageTest` — DTO `Page` и `PaginationPresenter`;
- `CategoryServiceTest` — дерево, URL, циклы, удаление родителя;
- `ArticleRepositoryTest` — published-фильтр, пагинация, фильтр запланированных статей, расширенные фильтры
  админки (тег, автор, даты, безопасная сортировка), похожие статьи по категориям и fallback, синхронизация связей,
  карта использования медиафайлов и точная замена пути;
- `BookRepositoryTest` — типы и статусы книг/глав, счётчики книг/глав без корзины и запланированных, публикация с будущей датой, расширенные фильтры админки (тип, статус `scheduled`, автор, даты, сортировка), уникальность slug,
  мягкое удаление/восстановление с каскадом, окончательное удаление, медиа-ссылки и `withTrashed()`;
- `BookCoverServiceTest` — портретная обрезка 600×900, JPEG, лимиты размера/пикселей и удаление файла;
- `ViewServiceTest` — подсчёт просмотров, дедупликация в сессии, боты/prefetch, дневные агрегаты, сводка по типам, график и топ, дельта к предыдущему периоду, фильтр типа топа, фильтр по автору, логирование сбоя без поломки страницы;
- `LoggerTest` — дневные файлы, ротация по сроку хранения, маскирование паролей/токенов/URL и JWT, чтение
  последних ошибок и безопасное поведение при недоступном каталоге;
- `PublicViewsHttpTest` — учёт просмотров статьи, книги и главы через публичные контроллеры;
- `AdminDashboardHttpTest` — карточки статей, книг и просмотров по типам в группах, блок «Запланировано», графики и топ с периодом и фильтром типа, скоуп роли/владельца, блок «Требует внимания» с быстрыми действиями (редактирование черновика, публикация с `redirect`, обложка, глава) и их скрытие от редактора, счётчик «Требует внимания» в сайдбаре и шапке, последние действия, виджет медиатеки с кнопкой «Обновить сводку», расширенная системная сводка (БД, бэкап с возрастом, cron, проблемы прав) и форма очистки кэша Twig, блок динамики системных проверок (пустое состояние, текущие/предыдущие значения, дельты и столбики), уведомления наблюдаемости с индикатором `#systemHealthIndicator` и их скрытие от редактора, admin-only сводки 404/редиректов, быстрые действия, доступный flash (`error` → `alert-danger`, `aria-live`) и порядок подключения общих скриптов;
- `MediaLibrarySummaryServiceTest` — рекурсивная сводка файлов и объёма по разделам, неиспользуемые файлы, корзина, ссылки и пустые состояния, `refresh_url`, попадание в файловый кэш и истечение TTL, пересчёт после повреждённого кэша и `clearCache()`;
- `DashboardFilterTest` — нормализация параметров дашборда и ссылки с сохранением `range`/`scope`/`type`;
- `AdminGlobalSearchHttpTest` — глобальный поиск по группам, статусы и корзина, ссылки редактирования/просмотра,
  экранирование LIKE и запроса, пустой запрос и отсутствие N+1 при загрузке глав;
- `AdminBookHttpTest` — CRUD книг и глав, запрет публикации без глав и удаления последней главы, корзина,
  восстановление с конфликтом slug, фильтры и сортировка с сохранением в URL, массовые действия и возврат редиректа,
  безопасный `redirect` при публикации (дашборд и fallback при внешнем URL), CSRF и санитайзер HTML, колонки
  просмотров, предпросмотр книги и главы с `noindex` без записи просмотров, контракт локального автосохранения в
  формах книги и главы;
- `PublicBookHttpTest` — `/books`, фильтр типа, карточка, глава, оглавление, навигация, скрытие непубличных,
  404 и SEO/меню;
- `SearchHttpTest` — выдача статей, книг и глав, исключения, пагинация и экранирование;
- `AdminArticleHttpTest` — список с бейджем/фильтром запланированных, расширенные фильтры, доступные размеры страницы и сортировка с сохранением
  в URL, доступные подписи и live-счётчик массового выбора, колонка просмотров, предпросмотр черновика с `noindex`, быстрые публикация/снятие с публикации, массовые
  действия с заменой категорий и ошибками по статьям, редирект, инвалидация кэша сводки медиатеки при обновлении/удалении статьи и восстановлении версии, проверка CSRF и контракт локального автосохранения в формах;
- `PageRepositoryTest` — сортировка страниц и футера, поиск по slug, уникальность slug, сохранение/удаление;
- `SettingsServiceTest` — фолбэк на `config/site.php`, сохранение и кэш, пустые значения, соцсети JSON,
  страницы футера, пороги наблюдаемости из конфига и настроек с валидацией и фолбэком;
- `PagesAndSettingsHttpTest` — CRUD страниц с санитайзером и CSRF, контракт локального автосохранения формы страницы,
  настройки сайта с валидацией (включая пороги наблюдаемости), публичная
  страница (SEO, контакты, футер, соцсети), 404 и включение страниц в `sitemap.xml`;
- `SanitizeContentCommandTest` — CLI-очистка HTML статей, статических страниц и глав книги (включая корзину):
  отчёт `--dry-run`, применение `--apply` без изменения `updated_at`, сохранение безопасного контента;
- `BackupServiceTest` — SQLite-снимок, состав ZIP и manifest, `--db-only`, ротация архивов и валидация `--keep`;
- `BackupCommandTest` — запуск `bin/backup.php` через `proc_open`: создание архива, `--quiet`, `BACKUP_DIR`,
  `--keep`, `--help`, ошибки опций, маркеры cron и запись сбоя в файловый лог;
- `TaskStatusServiceTest` — маркеры статусов cron без секретов, повреждённые/отсутствующие файлы;
- `MediaTrashCleanupTaskTest` — `--dry-run`, удаление просроченной корзины и маркеры задачи;
- `AdminActionServiceTest` — запись/фильтрация/экспорт журнала действий, расширенные фильтры `/admin/audit`, CSV с защитой от формул и очистка по дате;
- `AdminActionCleanupTaskTest` — `--dry-run` без маркера, удаление записей старше срока, граница cutoff и маркер ошибки;
- `AdminActionCleanupCommandTest` — CLI `bin/cleanup-admin-actions.php`: `--dry-run`, `--days`, `--help`, маркер успеха и ошибки опций;
- `SystemStatusServiceTest` — PHP/расширения, БД, диск, медиатека, бэкапы, права, cron (включая `system-check`), последние ошибки журнала и очистка кэша Twig;
- `SystemCheckHistoryServiceTest` — снимок из `overview()`, дозапись JSONL, пропуск повреждённых строк, `history()`/`dynamics()`, ретенция по дням и лимиту записей, игнорирование невалидных снимков;
- `SystemHealthServiceTest` — пороги из настроек/конфига, critical/warning-уведомления (ошибка cron, права, расширения, диск, отсутствие/старение бэкапа, `never`), сообщения и ссылки;
- `SystemCheckCommandTest` — запуск `bin/system-check.php` через `proc_open`: запись снимка и маркера успеха, `--dry-run` без изменений, `--quiet`, `--help`, неизвестные опции, ошибка с маркером и записью в лог;
- `AdminSystemHttpTest` — `/admin/system`, пункт меню, журнал ошибок с экранированием, CSRF-защита очистки кэша, flash и отсутствие веб-запуска бэкапа;
- `PathNormalizerTest` — нормализация путей и распознавание статических файлов;
- `RedirectServiceTest` — валидация пути/URL/кода, дублей и петель (включая цепочки и неактивные правила), CRUD,
  нормализация, `resolve()` с инкрементом `hits` и пропуском невалидных/неактивных правил;
- `NotFoundLogServiceTest` — запись только `GET`/`HEAD` вне статики с отбрасыванием query-строки и нормализацией,
  агрегация `hits`/`last_seen_at`, сортировка, удаление/очистка и безопасное логирование сбоя записи;
- `AdminRedirectHttpTest` — вкладки правил и журнала 404, пункт меню, CRUD редиректов с валидацией и CSRF,
  предзаполнение пути из записи, ссылка создания редиректа, удаление записи и очистка журнала;
- `MySqlDumpServiceTest` — форматирование SQL-литералов и идентификаторов для MySQL;
- `AuthServiceTest` — вход, выход, блокировка после 5 ошибок;
- `UserServiceTest` — создание автора с нормализацией email и хешированием пароля, подсчёт материалов с корзиной,
  смена профиля с проверкой текущего пароля, запреты удаления себя/последнего пользователя/автора с материалами;
- `AdminUserHttpTest` — профиль и смена пароля, CRUD авторов с валидацией и CSRF, защита удаления в списке и на
  сервере, flash-сообщения и 404 для несуществующего автора;
- `CsrfMiddlewareTest` — проверка токена из формы и заголовка `X-CSRF-Token`;
- `CoverImageServiceTest` — валидация (включая фактический размер содержимого), перекодирование и лимит веса,
  подкаталоги и удаление обложки;
- `ImageOptimizationServiceTest` — подбор качества JPEG/WebP, PNG level 9, перекодирование крупного PNG в WebP
  с сохранением прозрачности, валидация формата и лимита;
- `MediaReferenceServiceTest` — подсчёт, карта использования, замена пути и префикса папки в статьях, книгах и
  главах, включая мягко удалённые записи;
- `MediaManagerServiceTest` — списки с поиском/сортировкой, превью, папки, загрузка с оптимизацией, удаление,
  переименование и перемещение в медиатеке;
- `MediaHttpTest` — HTTP-контракты медиатеки через middleware: авторизация и редирект, CSRF, JSON-списки
  с пагинацией и использованием, загрузка, метаданные, папки, удаление/корзина/превью, лимиты и отчёты
  массовых операций; инвалидация кэша сводки после мутаций и `POST /admin/media/summary/refresh`;
- `MediaMetadataServiceTest` — alt/подпись: валидация длины и путей, атомарная запись, перенос при
  rename/move файлов и папок, очистка;
- `MediaTrashServiceTest` — корзина: перемещение с `meta.json`/`thumb.webp`, восстановление и `-restored-N`,
  сохранение метаданных, пересоздание папки, TTL/`purgeExpired()`, удаление и очистка;
- `MediaThumbnailServiceTest` — превью 480/960, mtime-инвалидация, fallback для мелких файлов, удаление;
- `ImageOrientationTest` — отображение EXIF-ориентаций и поворот/отражение GD-изображений;
- `RssFeedTest` — валидность XML и экранирование, книги и главы в ленте, исключения и общий лимит 20;
- `SearchServiceTest` — сниппеты для статей, книг, глав и строк, экранирование и обрезка по границе слова;
- `SeoServiceTest` — canonical, Open Graph, JSON-LD `Book`/`Chapter`, фолбэки описаний;
- `ContentRevisionServiceTest` — снимки и отсутствие дублей для статей, книг, глав и страниц, восстановление с
  созданием новой версии, проверка существования обложки, подбор уникального slug и очистка истории;
- `SqliteSchemaTest` — создание и повторное применение схемы SQLite, включая `books`, `book_chapters`,
  `content_views`, `content_revisions`, `redirects` и `not_found_logs`;
- `TwigLintCommandTest` — `bin/lint-twig.php`: валидные вложенные шаблоны, ошибка синтаксиса с файлом и
  отсутствующий каталог;
- `ArchitectureTest` — `declare(strict_types=1)`, `final`-контракты, `$guarded`, сырой SQL, `window.confirm()`
  и доступность flash-контейнера;
- `DevServerCommandTest` — справка, ошибки порта/опции и отсутствующего сида в `bin/dev-server.sh`.

## Статический анализ

```bash
composer stan
```

PHPStan уровня 5 анализирует `src/`. Для Eloquent-моделей свойства и query scope описаны через PHPDoc
(`@property`, `@method`), поэтому магические атрибуты не дают ложных ошибок.

## Чек-лист перед коммитом/merge

- [ ] `composer validate --no-check-publish`
- [ ] `composer check` или `composer check:quiet` (включает `php -l`, Twig lint, Biome, CS Fixer, PHPUnit, PHPStan)
- [ ] `composer audit:check` перед релизом или обновлением зависимостей
- [ ] Для staged PHP/JS/CSS достаточно `composer check:fast` (pre-commit hook)
- [ ] Smoke на MySQL и SQLite (если затронуты БД/запросы)
- [ ] Проверен рендер затронутых Twig-шаблонов
- [ ] В `git status` нет `.env`, `vendor/`, `*.sqlite`, `.php-cs-fixer.cache`
