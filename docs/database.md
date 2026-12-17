# База данных и модели

## Инициализация Eloquent

Проект не использует Laravel-скелет. Eloquent подключается через `Capsule` в `src/Core/Database.php`:

```php
$capsule = new Capsule();
$capsule->addConnection($config);
$capsule->setAsGlobal();
$capsule->bootEloquent();
```

`Database::boot(string $basePath, array $overrides = [])` возвращает настроенный Capsule и вызывается один раз в
`src/bootstrap.php`. Второй аргумент используется консольными командами (`--driver`, `--database`).

Переменные окружения читаются в порядке: аргументы метода → shell-окружение (`getenv`) → `$_SERVER` → `$_ENV`.
Это позволяет переопределять БД для smoke-тестов, не меняя `.env`.

### Конфигурация подключения

Драйвер выбирается переменной `DB_CONNECTION`.

**MySQL**

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=blog-2026
DB_USERNAME=admin
DB_PASSWORD=admin
```

Используются `charset=utf8mb4` и `collation=utf8mb4_unicode_ci`.

**SQLite**

```dotenv
DB_CONNECTION=sqlite
DB_DATABASE=/storage/database.sqlite
```

- Путь трактуется относительно корня проекта, если это не существующий абсолютный путь.
- Каталог и файл БД создаются автоматически.
- Включается `foreign_key_constraints = true`.
- Дополнительно выставляются `PRAGMA journal_mode=WAL`, `synchronous=NORMAL`, `busy_timeout=5000`.

## Инициализация схемы

Переносимая схема описана в `src/Core/Schema.php` через `Illuminate\Database\Schema\Blueprint` и работает с MySQL и
SQLite. Для MySQL актуальная SQL-версия находится в `sql/create.sql`.

```bash
# SQLite: создать схему и импортировать демо-данные
php bin/db-init.php --driver=sqlite --database=/tmp/blog.sqlite --fresh \
    --seed=sql/seed_blog_data_deepseek.sql

# MySQL: схема через Schema, сид — через mysql client
php bin/db-init.php --driver=mysql
mysql -u admin -p blog-2026 < sql/seed_blog_data_deepseek.sql
```

`bin/db-init.php` поддерживает `--fresh` (удалить таблицы), `--driver`, `--database`, `--seed`. Для SQLite сид
импортируется с преобразованием MySQL-экранирования `\n` в реальные переводы строк. Без `--fresh` команда
идемпотентно добавляет недостающие таблицы (включая `pages` и `settings`) в существующую БД.

Первый администратор создаётся командой:

```bash
php bin/create-user.php --email=admin@example.com --password='Vj7#mQ2pLx9a'
# или задайте ADMIN_NAME / ADMIN_EMAIL, пароль передайте флагом --password
```

Команда создаёт пользователя или обновляет существующего с тем же email. Пароль проверяется
`App\Security\PasswordPolicy` (12+ символов, буква и цифра); подробности — в [auth.md](auth.md).

## Схема

Таблицы:

| Таблица            | Назначение                                          |
|--------------------|-----------------------------------------------------|
| `users`            | Авторы                                              |
| `articles`         | Статьи                                              |
| `categories`       | Категории (поддерживают иерархию через `parent_id`) |
| `tags`             | Теги                                                |
| `pages`            | Статические страницы (`/pages/{slug}`)              |
| `settings`         | Настройки сайта (ключ `name` → `value`)             |
| `article_category` | Pivot статья ↔ категория                            |
| `article_tag`      | Pivot статья ↔ тег                                  |

Для существующих MySQL-баз без иерархии примените `sql/add_parent_id_in_to_categories.sql`. В `sql/create.sql`
колонки `parent_id`/`sort_order`, внешний ключ и индекс `idx_categories_parent_sort` уже присутствуют. Для статей
добавлен индекс `idx_articles_status_published (status, published_at)`.

У всех таблиц есть `created_at` и `updated_at`, поэтому `$timestamps = true` (по умолчанию) работает без настройки.
Формат дат по умолчанию — `Y-m-d H:i:s`, совпадает с БД.

Для SQLite схема создаётся через `Schema::create()`, поэтому `sql/create.sql` (MySQL-синтаксис) для неё не нужен.

## Модели

Модели находятся в `src/Models` и наследуют `Illuminate\Database\Eloquent\Model`. Они **не объявляются `final`**, чтобы
допускать наследование и тестовые двойники. Магические атрибуты и query scope описаны в PHPDoc (`@property`, `@method`),
чтобы PHPStan и IDE понимали типы без Larastan.

### Article

```php
class Article extends Model
{
    protected $fillable = [
        'author_id', 'title', 'slug', 'excerpt', 'content',
        'cover_path', 'status', 'published_at',
    ];

    protected $casts = [
        'status' => ArticleStatus::class,
        'published_at' => 'datetime',
    ];

    public function author(): BelongsTo;
    public function categories(): BelongsToMany;
    public function tags(): BelongsToMany;
    public function scopePublished(Builder $query): Builder;

    // Вычисляемые аксессоры для карточки поста (partials/post-card.html.twig)
    public function getImageAttribute(): string;
    public function getAltAttribute(): string;
    public function getDateAttribute(): string;
    public function getReadTimeAttribute(): int;
}
```

Вычисляемые атрибуты:

- `image` — возвращает `cover_path` или запасной путь `images/default-cover.jpg`;
- `alt` — заголовок статьи (`title`);
- `date` — дата публикации `published_at` в формате `d.m.Y`;
- `read_time` — примерное время чтения в минутах (из расчёта ~180 слов/мин, минимум 1 минута).

Отношения:

- `author()` — `belongsTo(User::class, 'author_id')`;
- `categories()` — `belongsToMany(Category::class, 'article_category', 'article_id', 'category_id')`;
- `tags()` — `belongsToMany(Tag::class, 'article_tag', 'article_id', 'tag_id')`.

### Category

Поддерживает бесконечную вложенность (паттерн *Adjacency List*) через внешний ключ `parent_id` на саму себя
(`ON DELETE SET NULL`) и ручную сортировку внутри одного уровня (`sort_order`).

```php
class Category extends Model
{
    protected $fillable = [
        'parent_id',
        'name',
        'slug',
        'description',
        'meta_title',
        'meta_description',
        'sort_order',
    ];

    protected $casts = [
        'parent_id' => 'integer',
        'sort_order' => 'integer',
    ];

    public function parent(): BelongsTo;
    public function children(): HasMany;
    public function childrenRecursive(): HasMany;
    public function articles(): BelongsToMany;
}
```

Отношения и сортировка:

- `parent()` — `belongsTo(self::class, 'parent_id')`;
- `children()` — `hasMany(self::class, 'parent_id')`, отсортировано по `sort_order ASC, name ASC`;
- `childrenRecursive()` — рекурсивная загрузка поддерева (`children()->with('childrenRecursive')`);
- `articles()` — `belongsToMany(Article::class, 'article_category', 'category_id', 'article_id')`.

> **Рекомендация:** для построения полного дерева категорий используйте `CategoryRepository::getTree()` (собирает
> иерархию в памяти за 1 запрос к БД и заполняет свойство `count` числом опубликованных статей) вместо ленивого обхода
> `children`, чтобы избежать проблемы N+1. Валидация от циклических ссылок и сборка иерархических URL выполняются через
> `CategoryService`.

### Tag

```php
class Tag extends Model
{
    protected $fillable = ['name', 'slug', 'description', 'meta_title', 'meta_description'];

    public function articles(): BelongsToMany;
}
```

Обратная сторона отношений использует те же pivot-таблицы.

### Page

```php
class Page extends Model
{
    protected $fillable = [
        'title', 'slug', 'content', 'meta_description', 'show_in_footer', 'sort_order',
    ];

    protected $casts = [
        'show_in_footer' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function url(): string; // '/pages/' . $slug
}
```

`content` очищается `ContentSanitizer` при сохранении из админки. `show_in_footer` управляет ссылкой в футере,
`sort_order` — порядком в списке и футере.

### Setting

```php
class Setting extends Model
{
    protected $fillable = ['name', 'value'];
}
```

Хранит пары ключ–значение для `SettingsService`: `site_name`, `site_author`, `site_description`,
`contact_email`, `contact_text`, `socials` (JSON-список `[{label, url, icon}]`). Если запись отсутствует,
пустая или таблица ещё не создана, используются значения из `config/site.php`.

### User

```php
class User extends Model
{
    protected $fillable = ['name', 'email', 'password_hash'];
    protected $hidden = ['password_hash'];

    public function articles(): HasMany;
}
```

> **Важно:** колонка пароля называется `password_hash`, а не стандартная `password` Laravel. Встроенную auth-логику без
> адаптации не подключать.

### ArticleStatus

```php
enum ArticleStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
```

Благодаря cast `'status' => ArticleStatus::class` значение приходит как enum:

```php
$article->status === ArticleStatus::Published; // true
$article->status->value;                       // 'published'
```

## Scope `published`

Определяет «опубликованные и доступные» статьи:

```php
public function scopePublished(Builder $query): Builder
{
    return $query
        ->where('status', ArticleStatus::Published->value)
        ->where(function (Builder $query): void {
            $query->whereNull('published_at')
                ->orWhere('published_at', '<=', Carbon::now());
        });
}
```

Использование:

```php
Article::published()->count();
Article::published()->orderByDesc('published_at')->get();
```

> В standalone `illuminate/database` глобального хелпера `now()` нет — используется `Illuminate\Support\Carbon::now()`.

## Примеры работы

### Выборка с отношениями

```php
$article = Article::query()
    ->with(['author', 'categories', 'tags'])
    ->where('slug', $slug)
    ->first();

echo $article->author->name;
foreach ($article->categories as $category) {
    echo $category->name;
}
```

### Работа с деревом категорий

```php
// Получение всего дерева категорий за 1 запрос (с количеством опубликованных статей в count)
$tree = $categoryRepository->getTree();

// Поиск категории по иерархическому пути
$category = $categoryRepository->findByPath('php/laravel/eloquent');

// Сохранение с проверкой на отсутствие циклов и генерация URL
$categoryService->save($category);
$url = $categoryService->buildUrl($category); // '/categories/php/laravel/eloquent'

// Постраничная выборка статей категории и всех её вложенных подкатегорий
$categoryIds = $categoryService->getDescendantIdsWithSelf($category);
$page = $articleRepository->paginatePublishedByCategoryIds($categoryIds, page: 1, perPage: 10);
```

### Сохранение и синхронизация связей

```php
$article = new Article([
    'author_id' => $user->id,
    'title' => 'Новая статья',
    'slug' => 'novaya-statya',
    'status' => ArticleStatus::Draft,
]);

$article->save();
$article->categories()->sync([1, 3]);
$article->tags()->sync([2, 5]);
```

Репозиторий `ArticleRepository::save()` делает это в транзакции:

```php
$article->getConnection()->transaction(function () use ($article, $categoryIds, $tagIds): void {
    $article->save();

    if ($categoryIds !== null) {
        $article->categories()->sync($categoryIds);
    }

    if ($tagIds !== null) {
        $article->tags()->sync($tagIds);
    }
});
```

### Удаление

Пивот-связи удаляются каскадно (`ON DELETE CASCADE`), а дочерние категории при удалении родителя становятся корневыми
(`ON DELETE SET NULL`):

```php
$article->delete();
$category->delete();
```

## Соглашения по именованию

- Атрибуты — snake_case (`author_id`, `parent_id`, `sort_order`, `cover_path`, `published_at`).
- Связи — camelCase (`$article->categories`, `$category->parent`, `$category->children`).
- Даты — объекты `Carbon` (реализует `DateTimeInterface`).
- Массовое присваивание ограничено `$fillable`; не использовать `$guarded = []`.

## Репозитории

| Репозиторий          | Основные методы                                                                                                                      |
|----------------------|--------------------------------------------------------------------------------------------------------------------------------------|
| `ArticleRepository`  | `findById`, `findPublishedBySlug`, `findLatestPublished`, `findRelatedPublished`, `findPreviousPublished`, `findNextPublished`, `paginatePublished`, `paginatePublishedByCategoryIds`, `countPublished`, `countByCoverPath`, `countByMediaPath`, `countUsageMap`, `replaceMediaFile`, `rewriteMediaPrefix`, `save`, `delete` |
| `CategoryRepository` | `findById`, `findBySlug`, `findByPath`, `findAll`, `getTree`, `findSubtreeById`, `getAncestors`, `findByArticleId`, `save`, `delete` |
| `PageRepository`     | `findById`, `findBySlug`, `findAll`, `findForFooter`, `slugExists`, `save`, `delete`                                                 |
| `SettingsRepository` | `all`, `saveMany`                                                                                                                    |
| `TagRepository`      | `findById`, `findBySlug`, `findAll`, `findByArticleId`, `save`, `delete`                                                             |
| `UserRepository`     | `findById`, `findByEmail`, `save`, `delete`                                                                                          |

`ArticleRepository::findRelatedPublished(int $articleId, array $categoryIds, int $limit = 3)` выбирает только
опубликованные статьи (`published()`), исключает текущую и сортирует по `published_at`/`id`. Если у статьи есть
категории, выборка ограничивается ими; без категорий возвращаются последние опубликованные материалы.

`ArticleRepository::findPreviousPublished()` и `findNextPublished()` возвращают соседей статьи в публичной ленте:
предыдущая — более старая, следующая — более новая. Учитываются только опубликованные статьи; при совпадении
`published_at` порядок определяется по `id`, а статьи с `published_at = NULL` считаются самыми старыми.

Репозитории не содержат SQL вручную — только Eloquent-запросы. Подробнее о постраничной
выборке: [Пагинация](pagination.md).
