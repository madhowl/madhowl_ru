# AGENTS.md — Правила работы с проектом `mvc-2026`

## Обзор проекта

`mvc-2026` — блог на собственном MVC-слое на **PHP 8.3+** без Laravel-скелета. В качестве ORM используется standalone `illuminate/database` (^12.0), роутинг — `league/route` (^7.0), DI — `league/container` (^5.2), шаблонизатор — `twig/twig` (^3.31), HTTP — `laminas/laminas-diactoros` + `laminas/laminas-httphandlerrunner`.

Подробная документация находится в каталоге `docs/`:
- `docs/architecture.md` — слои, поток запроса, DI, таблица маршрутов, контроллеры и сервисы.
- `docs/database.md` — инициализация Capsule, схема, модели, scopes, репозитории.
- `docs/pagination.md` — DTO `Page` и `PaginationPresenter`.
- `docs/development.md` — команды, соглашения, smoke-проверки и Gitflow.

---

## Архитектура и соглашения по коду

### Направление зависимостей
```
Controller ──▶ Service ──▶ Repository ──▶ Eloquent Model ──▶ Database
     │                           │
     ├──▶ PaginationPresenter ───┴──▶ Page DTO
     └──▶ FrontView (Twig)
```

### Обязательные правила PHP
- В начале **каждого** PHP-файла должен быть `declare(strict_types=1);`.
- PSR-4: пространство имён `App\` соответствует каталогу `src/`.
- **Модели (`src/Models`) НЕ объявляются `final`** (Eloquent рассчитан на наследование и тестовые двойники). `ArticleStatus` находится в `App\Models\ArticleStatus`.
- **Репозитории, сервисы, DTO и конечные контроллеры объявляются `final`**. Базовые контроллеры (`AbstractController`, `AbstractFrontController`) — `abstract`.
- Массовое присваивание в моделях ограничено `$fillable`; **запрещено** использовать `$guarded = []`.
- Работа с датами — только через `Illuminate\Support\Carbon` / `DateTimeInterface` (глобального хелпера `now()` нет).
- **Запрещено** писать сырой SQL в контроллерах и сервисах — все запросы к БД выполняются через репозитории и Eloquent.

### Слои приложения
1. **Контроллеры (`src/Controllers`)**:
   - Наследуются от `AbstractController` (или `AbstractFrontController`, если странице нужен сайдбар).
   - Принимают `ServerRequestInterface` и массив параметров маршрута `array $args`.
   - Возвращают `Psr\Http\Message\ResponseInterface`, оборачивая HTML-строку через `$this->responseWrapper($html)`.
   - При отсутствии сущности выбрасывают `League\Route\Http\Exception\NotFoundException` (404 обрабатывается централизованно в `public/index.php`).
2. **Представления (`src/Views/FrontView.php`)**:
   - Тонкая обёртка над `Twig\Environment`. Не работает с HTTP-объектами и всегда возвращает отрендеренный HTML в виде `string`.
   - Шаблоны страниц лежат в `templates/front/pages/`, переиспользуемые блоки — в `templates/partials/`.
3. **DI-контейнер и роутинг (`src/bootstrap.php`)**:
   - Autowiring не используется: все сервисы, репозитории и контроллеры регистрируются явно через `$container->add(...)` с `addArgument()` / `addArguments()`.
   - Объекты с подключением (`Capsule`, `ConnectionInterface`) регистрируются через `$container->addShared(...)`.
   - Статичные маршруты регистрируются **выше** маршрутов с регулярными выражениями (`{slug}`, `{path}`).

---

## База данных

- Схема хранится в `sql/create.sql`, тестовые данные — в `sql/seed_*.sql` (миграции Laravel не используются).
- При изменении схемы необходимо проверять совместимость как с **MySQL 8**, так и с **SQLite** (в `Database.php` для SQLite включён `foreign_key_constraints = true`).
- Избегать проблемы N+1: для дерева категорий использовать `CategoryRepository::getTree()` / `CategoryService::getTreeWithUrls()`, для карточек постов — `CategoryService::attachCategoryDataToArticles()`.

---

## Инструменты и MCP

При работе над задачами используй подключённые MCP-серверы (если доступны):
- **Context7**: сверяй актуальные сигнатуры `illuminate/database` 12, `league/route` 7, `league/container` 5 и `twig/twig` 3 перед генерацией кода.
- **Database (MySQL / SQLite)**: проверяй реальную структуру таблиц, индексы и внешние ключи перед написанием запросов в репозиториях.
- **Playwright**: проверяй рендер новых и изменённых Twig-шаблонов, ссылки и пагинацию.

---

## Инструменты и ускорение разработки

- Полный набор проверок: `composer check`; компактный вывод без длинных логов — `composer check:quiet`.
- Быстрая проверка только staged/указанных PHP/JS/CSS-файлов: `composer check:fast` или `bash bin/check-fast.sh <files...>`.
- Один тест: `composer test:one -- tests/AdminDashboardHttpTest.php`.
- Проверка синтаксиса Twig-шаблонов: `composer twig:lint`.
- Проверка JS/CSS: `composer frontend:check` (Biome; fallback `node --check` без `npm install`).
- UX-смоук Playwright на временной SQLite: `composer ui:smoke` (после `npm install` и установки браузера).
- Локальный дев-сервер на временной SQLite: `composer dev` (`--reset`, `--no-seed`, `--port=`, `--database=`).
- Аудит зависимостей: `composer audit` / `composer audit:check` (перед релизом/обновлением зависимостей).
- Git hooks включаются один раз: `bash bin/install-git-hooks.sh`. Pre-commit запускает `bin/check-fast.sh`
  для staged PHP/JS/CSS, pre-push — `composer check:quiet` и `composer validate` (`SKIP_PRE_PUSH=1` для отладки).
- Project-skills в `.opencode/skills/`: `admin-feature`, `db-schema`, `media-library`, `ui-verify`,
  `release-check`. Загружать через `skill` вместо перечитывания всей документации.
- Поиск: `.ignore` исключает тяжёлые SQL-сиды и `public/assets/vendors/`; для структурного поиска использовать
  `rg`/`ast-grep` вместо чтения больших файлов.
- В локальном `opencode.json` (gitignored) можно включить `"lsp": true` для PHP Intelephense; MCP-серверы
  Context7/MySQL/Playwright использовать точечно и возвращать компактный JSON без полных snapshot.

## Регламент Gitflow (строго обязателен)

1. Основная ветка разработки — `dev`. Прямые коммиты в `dev` и `master` запрещены.
2. Каждая новая задача выполняется в отдельной ветке `future/<название>`, созданной от `dev`:
   ```bash
   git switch dev
   git checkout -b future/<название>
   ```
3. Коммиты делаются атомарно — по одному логическому изменению на коммит (например: отдельно репозиторий/сервис, отдельно представление/шаблон, отдельно контроллер/роутинг, отдельно документация).
4. При добавлении новых маршрутов, контроллеров, сервисов или методов репозиториев обязательно обновлять документацию в `docs/` в рамках той же фичи.
5. Завершение фичи выполняется слиянием в `dev` с флагом `--no-ff`:
   ```bash
   git switch dev
   git merge --no-ff future/<название> -m "Merge branch 'future/<название>' into dev"
   git branch -d future/<название>
   ```

---

## Чек-лист перед коммитом и merge в `dev`

Перед каждым коммитом и перед слиянием ветки `future/*` в `dev` обязательно выполни:
1. Проверка синтаксиса PHP:
   ```bash
   find src public -name '*.php' -exec php -l {} \;
   ```
2. Форматирование и проверка стиля кода (`@PER-CS`):
   ```bash
   vendor/bin/php-cs-fixer fix --dry-run --diff
   ```
3. Проверка `composer.json`:
   ```bash
   composer validate --no-check-publish
   ```
4. Временные скрипты запускать только из `/tmp`. В `git status` не должно быть `.env`, `vendor/`, `*.sqlite`, `.php-cs-fixer.cache` и временных файлов.
5. Быстрая предпроверка изменённых файлов — `composer check:fast` (автоматически в pre-commit после
   `bash bin/install-git-hooks.sh`), полный набор перед merge — `composer check` или `composer check:quiet`.
6. Архитектурные инварианты проверяются `tests/ArchitectureTest.php`; при добавлении нового правила в
   `AGENTS.md` дополняй и этот тест. Перед релизом/обновлением зависимостей — `composer audit:check`.

