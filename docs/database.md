# База данных и модели

## Инициализация Eloquent

Проект не использует Laravel-скелет. Eloquent подключается через `Capsule` в `src/Core/Database.php`:

```php
$capsule = new Capsule();
$capsule->addConnection($config);
$capsule->setAsGlobal();
$capsule->bootEloquent();
```

`Database::boot($basePath)` возвращает настроенный Capsule и вызывается один раз в `src/bootstrap.php`.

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
- Включается `foreign_key_constraints = true`.
- Дополнительно выставляются `PRAGMA journal_mode=WAL`, `synchronous=NORMAL`, `busy_timeout=5000`.

## Схема

Схема остаётся в `sql/create.sql` (миграции Laravel не используются). Таблицы:

| Таблица | Назначение |
|---|---|
| `users` | Авторы |
| `articles` | Статьи |
| `categories` | Категории |
| `tags` | Теги |
| `article_category` | Пivot статья ↔ категория |
| `article_tag` | Pivot статья ↔ тег |

У всех таблиц есть `created_at` и `updated_at`, поэтому `$timestamps = true` (по умолчанию) работает без настройки. Формат дат по умолчанию — `Y-m-d H:i:s`, совпадает с БД.

## Модели

Модели находятся в `src/Models` и наследуют `Illuminate\Database\Eloquent\Model`. Они **не объявляются `final`**, чтобы допускать наследование и тестовые двойники.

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
}
```

Отношения:

- `author()` — `belongsTo(User::class, 'author_id')`;
- `categories()` — `belongsToMany(Category::class, 'article_category', 'article_id', 'category_id')`;
- `tags()` — `belongsToMany(Tag::class, 'article_tag', 'article_id', 'tag_id')`.

### Category и Tag

```php
class Category extends Model
{
    protected $fillable = ['name', 'slug', 'description', 'meta_title', 'meta_description'];

    public function articles(): BelongsToMany;
}
```

Аналогично `Tag`. Обратная сторона отношений использует те же pivot-таблицы.

### User

```php
class User extends Model
{
    protected $fillable = ['name', 'email', 'password_hash'];
    protected $hidden = ['password_hash'];

    public function articles(): HasMany;
}
```

> **Важно:** колонка пароля называется `password_hash`, а не стандартная `password` Laravel. Встроенную auth-логику без адаптации не подключать.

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
Article::query()->published()->count();
Article::query()->published()->orderByDesc('published_at')->get();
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

Пивот-связи удаляются каскадно (`ON DELETE CASCADE`):

```php
$article->delete();
```

## Соглашения по именованию

- Атрибуты — snake_case (`author_id`, `cover_path`, `published_at`).
- Связи — camelCase (`$article->categories`, `$article->author`).
- Даты — объекты `Carbon` (реализует `DateTimeInterface`).
- Массовое присваивание ограничено `$fillable`; не использовать `$guarded = []`.

## Репозитории

| Репозиторий | Основные методы |
|---|---|
| `ArticleRepository` | `findById`, `findPublishedBySlug`, `paginatePublished`, `countPublished`, `save`, `delete` |
| `CategoryRepository` | `findById`, `findBySlug`, `findAll`, `findByArticleId`, `save`, `delete` |
| `TagRepository` | `findById`, `findBySlug`, `findAll`, `findByArticleId`, `save`, `delete` |
| `UserRepository` | `findById`, `findByEmail`, `save`, `delete` |

Репозитории не содержат SQL вручную — только Eloquent-запросы. Подробнее о постраничной выборке: [Пагинация](pagination.md).
