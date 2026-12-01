# Разработка

## Требования

- PHP 8.3+ с расширениями `pdo`, `pdo_mysql` (и/или `pdo_sqlite`).
- Composer 2.
- MySQL 8 (основная БД) или SQLite (для локальной разработки/тестов).

## Установка

```bash
composer install
```

Создайте `.env` в корне проекта:

```dotenv
TEMPLATES_PATH=templates

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=blog-2026
DB_USERNAME=admin
DB_PASSWORD=admin

# Для SQLite:
# DB_CONNECTION=sqlite
# DB_DATABASE=/storage/database.sqlite
```

Подготовьте БД:

```bash
mysql -u admin -p blog-2026 < sql/create.sql
mysql -u admin -p blog-2026 < sql/seed_blog_data_deepseek.sql
```

Для SQLite создайте файл `storage/database.sqlite` и примените совместимую схему (таблицы должны соответствовать
`sql/create.sql`).

## Запуск

```bash
php -S localhost:8000 -t public
```

## Команды

| Задача                       | Команда                                            |
|------------------------------|----------------------------------------------------|
| Установка зависимостей       | `composer install`                                 |
| Проверка `composer.json`     | `composer validate --no-check-publish`             |
| Синтаксис PHP                | `find src public -name '*.php' -exec php -l {} \;` |
| Стиль кода                   | `vendor/bin/php-cs-fixer fix`                      |
| Проверка стиля без изменений | `vendor/bin/php-cs-fixer fix --dry-run --diff`     |
| Пересборка автозагрузки      | `composer dump-autoload`                           |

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

### Пагинация

Проверьте сценарии из [pagination.md](pagination.md#проверка):

- пустая выборка (`total = 0`);
- первая/средняя/последняя страницы;
- `page = 0`, `page = -5`, `page = 9999`;
- корректность `from`/`to`;
- наличие `dots`;
- рендер `partials/pagination.html.twig`.

### SQLite

Временно переключите `.env`:

```dotenv
DB_CONNECTION=sqlite
DB_DATABASE=/storage/database.sqlite
```

Убедитесь, что CRUD, связи, `ON DELETE SET NULL` для категорий и каскадное удаление pivot-записей работают.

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

## Чек-лист перед коммитом/merge

- [ ] `composer validate --no-check-publish`
- [ ] `php -l` по изменённым файлам
- [ ] `vendor/bin/php-cs-fixer fix --dry-run --diff` — без замечаний
- [ ] Smoke на MySQL и SQLite (если затронуты БД/запросы)
- [ ] Проверен рендер затронутых Twig-шаблонов
- [ ] В `git status` нет `.env`, `vendor/`, `*.sqlite`, `.php-cs-fixer.cache`
