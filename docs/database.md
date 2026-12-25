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
идемпотентно добавляет недостающие таблицы (включая `pages`, `settings`, `books`, `book_chapters`,
`content_revisions`, `redirects`, `not_found_logs` и `admin_actions`), а также недостающие колонки `deleted_at`
в существующие таблицы `articles` и `pages` и колонку `users.role` (существующим пользователям проставляется
`admin`).

Первый администратор создаётся командой:

```bash
php bin/create-user.php --email=admin@example.com --password='Vj7#mQ2pLx9a'
# роль редактора: --role=editor (по умолчанию admin)
# или задайте ADMIN_NAME / ADMIN_EMAIL, пароль передайте флагом --password
```

Команда создаёт пользователя или обновляет существующего с тем же email (включая имя, пароль и роль). Пароль проверяется
`App\Security\PasswordPolicy` (12+ символов, буква и цифра); подробности — в [auth.md](auth.md). Те же правила
действуют в веб-формах `/admin/users` и `/admin/profile`.

## Схема

Таблицы:

| Таблица            | Назначение                                          |
|--------------------|-----------------------------------------------------|
| `users`            | Авторы и пользователи админки (`role` = `admin`/`editor`) |
| `articles`         | Статьи (`status`, обложка, soft delete)              |
| `categories`       | Категории (поддерживают иерархию через `parent_id`) |
| `tags`             | Теги                                                |
| `pages`            | Статические страницы (`/pages/{slug}`, soft delete)  |
| `settings`         | Настройки сайта (ключ `name` → `value`)             |
| `books`            | Книги и учебники (`type`, `status`, обложка, soft delete) |
| `book_chapters`    | HTML-главы книг (`book_id` → `books.id` ON DELETE CASCADE) |
| `content_revisions`| JSON-снимки текстовых полей статей, книг, глав и страниц (`revisionable_type`, `revisionable_id`, номер, `snapshot`) |
| `content_views`    | Дневные агрегаты просмотров статей, книг и глав (`viewable_type`, `viewable_id`, `viewed_on`, `view_count`) |
| `redirects`        | Правила перенаправлений (`source_path` unique, `target_url`, код 301/302/308, активность, `hits`) |
| `not_found_logs`   | Агрегированный журнал 404 (`path` unique, `hits`, `last_seen_at`) |
| `admin_actions`    | Журнал ключевых действий администраторов и редакторов (`user_id` → `users.id` ON DELETE SET NULL) |
| `article_category` | Pivot статья ↔ категория                            |
| `article_tag`      | Pivot статья ↔ тег                                  |

Для существующих MySQL-баз без иерархии примените `sql/add_parent_id_in_to_categories.sql`. В `sql/create.sql`
колонки `parent_id`/`sort_order`, внешний ключ и индекс `idx_categories_parent_sort` уже присутствуют. Для статей
добавлены индекс `idx_articles_status_published (status, published_at)`, колонка `deleted_at` (`SoftDeletes`) и
индекс `idx_articles_deleted_at`. Страницы также используют `deleted_at` с индексом `idx_pages_deleted_at`.
Для уже существующих SQLite/MySQL-баз колонки `deleted_at` и индексы добавляет `Schema::create()` при следующем
запуске без `--fresh`; `sql/create.sql` синхронизирован с этой схемой.

`books` содержит портретную обложку `cover_path`, статус (`draft`/`published`/`archived`), дату публикации,
сортировку, `meta_description` (до 512) и `deleted_at` (`SoftDeletes`). Для выборок добавлены индексы
`(type, status, published_at)`, `(status, published_at)` и `deleted_at`. `book_chapters` хранит HTML-контент
главы, `sort_order`, timestamps и `deleted_at`, связан с книгой внешним ключом `ON DELETE CASCADE`, уникальность
`(book_id, slug)` и сортировка обеспечиваются репозиториями среди активных записей.

У всех таблиц есть `created_at` и `updated_at`, поэтому `$timestamps = true` (по умолчанию) работает без настройки.
Формат дат по умолчанию — `Y-m-d H:i:s`, совпадает с БД.

`content_revisions` хранит историю версий материалов: `revisionable_type` (`article|book|chapter|page`) и
`revisionable_id` образуют полиморфную ссылку без внешнего ключа, `revision_number` — номер версии с начала
истории, `snapshot` — JSON-объект с текстовыми полями. Уникальный индекс
`content_revisions_target_version_unique` по `(revisionable_type, revisionable_id, revision_number)` защищает от
дублей, индекс `content_revisions_target_created` ускоряет выборку истории. Таблица создаётся идемпотентно в
`Schema::create()` и присутствует в `sql/create.sql`; при окончательном удалении материала его записи удаляются
через `ContentRevisionService`.

`content_views` не имеет внешних ключей: полиморфная ссылка `(viewable_type, viewable_id)` хранит тип из
`App\Models\ViewTarget` (`article`, `book`, `chapter`) и ID материала, `viewed_on` — дату просмотра, а
`view_count` — счётчик за день. Уникальный индекс `content_views_target_date_unique` по
`(viewable_type, viewable_id, viewed_on)` обеспечивает одну запись на материал в сутки. Модель
`App\Models\ContentView` приведена в [statistics.md](statistics.md).

`redirects` хранит правила редиректов без внешних ключей: уникальный `source_path` (нормализованный путь до
255 символов), `target_url` до 1024 символов, `status_code` (`301`/`302`/`308`), `is_active` (индекс
`idx_redirects_is_active`) и `hits` (счётчик переходов, обновляется без изменения `updated_at`). Валидация пути,
цели и петель выполняется `RedirectService`; разрешение правил — только при обработке 404. `not_found_logs`
хранит агрегированные 404 без внешних ключей: уникальный `path` до 255 символов, `hits` и `last_seen_at` с
индексом `idx_not_found_logs_last_seen`; query-строка и статика не записываются. Обе таблицы создаются
идемпотентно в `Schema::create()` и присутствуют в `sql/create.sql`; для существующей БД достаточно запустить
`php bin/db-init.php` без `--fresh`.

`admin_actions` хранит журнал действий: снимок пользователя (`user_id` с `ON DELETE SET NULL`, `user_name`,
`user_email`), код `action` до 100 символов, `entity_type`/`entity_id`, подпись `label` до 255 символов, `ip_address`
до 45 символов и timestamps. Индексы `idx_admin_actions_created (created_at, id)`, `idx_admin_actions_action`,
`idx_admin_actions_entity (entity_type, entity_id)` и `idx_admin_actions_user` ускоряют ленту и фильтр журнала;
старые записи удаляются командой `php bin/cleanup-admin-actions.php` по `created_at` (по умолчанию старше 90 дней).
Подробности — в [security.md](security.md#журнал-действий-администраторов). Колонка `users.role` (`varchar(20)`,
по умолчанию `admin`) добавлена в `sql/create.sql` и идемпотентно создаётся `Schema::upgradeUsers()`.

Для SQLite схема создаётся через `Schema::create()`, поэтому `sql/create.sql` (MySQL-синтаксис) для неё не нужен.

## Модели

Модели находятся в `src/Models` и наследуют `Illuminate\Database\Eloquent\Model`. Они **не объявляются `final`**, чтобы
допускать наследование и тестовые двойники. Магические атрибуты и query scope описаны в PHPDoc (`@property`, `@method`),
чтобы PHPStan и IDE понимали типы без Larastan.

### Article

```php
class Article extends Model
{
    use SoftDeletes;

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

При мягком удалении статья получает `deleted_at`, скрывается с публичных страниц и из активных списков, но её
связи и статистика просмотров сохраняются. Восстановление возвращает статью в активные; окончательное удаление
удаляет запись физически (pivot-связи очищаются каскадом), а `ViewService::forget()` удаляет её просмотры.
Проверка уникальности `slug` учитывает корзину (`withTrashed()`), чтобы восстановление не создавало конфликтов.

### Book

```php
class Book extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'type', 'author_id', 'title', 'slug', 'subtitle', 'annotation',
        'cover_path', 'status', 'published_at', 'sort_order', 'meta_description',
    ];

    protected $casts = [
        'type' => BookType::class,
        'status' => BookStatus::class,
        'published_at' => 'datetime',
        'sort_order' => 'integer',
    ];

    public function author(): BelongsTo;
    public function chapters(): HasMany; // orderBy sort_order, id
    public function scopePublished(Builder $query): Builder;

    public function isScheduled(): bool;
    public function isLive(): bool;
    public function url(): string; // '/books/' . $slug

    // Аксессоры для карточки книги
    public function getImageAttribute(): string; // cover_path или images/default-cover.jpg
    public function getAltAttribute(): string;   // title
    public function getDateAttribute(): string;  // published_at->format('d.m.Y') или ''
}
```

Типы и статусы — enum в `App\Models`:

```php
enum BookType: string
{
    case Book = 'book';
    case Textbook = 'textbook';
}

enum BookStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
```

`scopePublished()` отбирает только `status = published` и (`published_at IS NULL` или `<= now()`). Книги в
`draft`, `archived`, запланированные на будущее и мягко удалённые скрыты на сайте вместе с главами.

### BookChapter

```php
class BookChapter extends Model
{
    use SoftDeletes;

    protected $fillable = ['book_id', 'title', 'slug', 'content', 'sort_order'];

    protected $casts = ['sort_order' => 'integer'];

    public function book(): BelongsTo;
}
```

Главы не имеют собственного статуса: они видны только когда опубликована и доступна их книга. `content`
очищается `ContentSanitizer` при сохранении из админки. Сортировка — `sort_order ASC, id ASC`; активная глава
уникальна по `(book_id, slug)`. При мягком удалении книги главы также помечаются удалёнными; восстановление
возвращает их, окончательное удаление удаляет строки каскадом внешнего ключа.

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
- Для админки `findAllWithLinkedArticleCounts()` возвращает категории с `articles_count` (включая статьи в корзине),
  `countLinkedArticles()` считает связанные статьи перед удалением категории.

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

`TagRepository::findAllWithCounts()` и `countLinkedArticles()` учитывают все связанные статьи, включая мягко
удалённые. При удалении тега pivot-связи удаляются внешним ключом `ON DELETE CASCADE`, а сами статьи сохраняются.

Обратная сторона отношений использует те же pivot-таблицы.

### Page

```php
class Page extends Model
{
    use SoftDeletes;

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
`sort_order` — порядком в списке и футере. Удалённые страницы (`deleted_at`) исключаются из публичного списка,
футера и `sitemap.xml`, но остаются доступны в корзине админки; проверка уникальности `slug` учитывает корзину.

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
    protected $fillable = ['name', 'email', 'password_hash', 'role'];
    protected $hidden = ['password_hash'];
    protected $casts = ['role' => UserRole::class];

    public function isAdmin(): bool;
    public function roleLabel(): string; // Администратор / Редактор
    public function articles(): HasMany;
    public function books(): HasMany;
}
```

Роль задаётся backed enum `App\Models\UserRole` (`admin`/`editor`) и по умолчанию равна `admin`. Связи `articles` и
`books` используются для подсчёта материалов автора (`withCount()`), причём статьи и книги учитываются вместе с мягко
удалёнными записями (без `SoftDeletingScope`). Поле `articles.author_id` и `books.author_id` также определяет владение
материалом: редактор может изменять только свои статьи и книги, а главы наследуют автора книги; у страниц отдельного
автора нет, они остаются общими. Удаление пользователя не каскадируется на контент: `UserService`
запрещает удалять автора со статьями или книгами, себя, последнего пользователя и последнего администратора, а также
понижать единственного администратора.

> **Важно:** колонка пароля называется `password_hash`, а не стандартная `password` Laravel. Встроенную auth-логику без
> адаптации не подключать.

### RedirectRule и NotFoundLog

```php
class RedirectRule extends Model
{
    protected $table = 'redirects';
    protected $fillable = ['source_path', 'target_url', 'status_code', 'is_active', 'hits'];
    protected $casts = [
        'status_code' => 'integer',
        'is_active' => 'boolean',
        'hits' => 'integer',
    ];
}

class NotFoundLog extends Model
{
    protected $fillable = ['path', 'hits', 'last_seen_at'];
    protected $casts = [
        'hits' => 'integer',
        'last_seen_at' => 'datetime',
    ];
}
```

Модели не объявляются `final` и не содержат логики валидации: правила путей, URL, петель и фильтрация
статики/`GET`/`HEAD` находятся в `RedirectService` и `NotFoundLogService`. Для `RedirectRule` явно задана
таблица `redirects` (иначе Eloquent ожидал бы `redirect_rules`).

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

`Book::published()` устроен аналогично; главы публично доступны только через связь с опубликованной книгой
(`whereHas('book', fn ($q) => $q->published())`), а мягко удалённые записи отсекает `SoftDeletes`.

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
| `ArticleRepository`  | `findById`, `findByIdWithRelations` (с `withTrashed`), `findPublishedBySlug`, `findLatestPublished`, `findRelatedPublished`, `findPreviousPublished`, `findNextPublished`, `paginatePublished`, `paginatePublishedByCategoryIds`, `paginateForAdmin` (с корзиной), `countPublished`, `countAll`, `countByStatus`, `countByAuthor` (с корзиной), `countStaleDrafts`, `countOverdueScheduled`, `countPublishedWithoutCategory`, `countPublishedWithoutCover`, `countPublishedWithoutExcerpt`, `findStaleDraft`, `findOverdueScheduled`, `findPublishedWithoutCategory`, `findPublishedWithoutCover`, `findPublishedWithoutExcerpt`, `countByCoverPath`, `countByMediaPath`, `countUsageMap`, `replaceMediaFile`, `rewriteMediaPrefix`, `save`, `publishNow`, `unpublish`, `delete`, `restore`, `forceDelete` |
| `BookRepository`     | `findById`, `findByIdWithTrashed`, `findByIdWithChapters`, `findPublishedBySlug`, `paginatePublished`, `paginateForAdmin`, `findPublishedForFeed`, `findLatestChaptersForFeed`, `findPublishedForSitemap`, `slugExists`, `countAll`, `countPublished`, `countByStatus`, `countChapters`, `countByAuthor` (с корзиной), `countStaleDrafts`, `countOverdueScheduled`, `countPublishedWithoutChapters`, `findStaleDraft`, `findOverdueScheduled`, `findPublishedWithoutChapters`, `countByCoverPath`, `countByMediaPath`, `countUsageMap`, `replaceMediaFile`, `rewriteMediaPrefix`, `save`, `delete`, `restore`, `forceDelete` |
| `BookChapterRepository` | `findById`, `findByIdWithTrashed`, `findBySlug`, `findAllByBook` (с корзиной), `findPrevious`, `findNext`, `countActiveByBook`, `maxSortOrder`, `slugExists`, `save`, `delete`, `restore`, `forceDelete` |
| `SearchRepository`   | `paginatePublished` — единая выдача статей, книг и глав с релевантностью и пагинацией |
| `CategoryRepository` | `findById`, `findBySlug`, `findByPath`, `findAll`, `findAllWithLinkedArticleCounts`, `countLinkedArticles`, `getTree`, `findSubtreeById`, `getAncestors`, `findByArticleId`, `save`, `delete` |
| `PageRepository`     | `findById`, `findByIdWithTrashed`, `findBySlug`, `findAll`, `findAllInTrash`, `findForFooter`, `slugExists`, `save`, `delete`, `restore`, `forceDelete` |
| `RedirectRepository` | `findById`, `findBySourcePath`, `findActiveBySourcePath`, `findAll`, `sourceTargetMap`, `save`, `delete`, `incrementHits`                                  |
| `NotFoundLogRepository` | `findById`, `findByPath`, `findAll`, `recordVisit`, `save`, `delete`, `clear`                                                                                      |
| `SettingsRepository` | `all`, `saveMany`                                                                                                                    |
| `TagRepository`      | `findById`, `findBySlug`, `findAll`, `findAllWithCounts` (с корзиной), `countLinkedArticles`, `findByArticleId`, `save`, `delete` |
| `UserRepository`     | `findById`, `findByEmail`, `findAllWithContentCounts`, `countAll`, `emailExists`, `save`, `delete`                                   |
| `ViewRepository`     | `increment`, `total`, `totalsByTarget`, `dailyTotals`, `topTargets`, `totalsFor`, `deleteFor`, `deleteForBook`                       |

`ArticleRepository` и `BookRepository` также содержат парные методы для блока дашборда «Требует внимания»:
`countStaleDrafts()`/`findStaleDraft()` (черновики старше 14 дней), `countOverdueScheduled()`/`findOverdueScheduled()`
(черновик или архив с `published_at <= now`), а также `countPublishedWithoutCategory()`/`findPublishedWithoutCategory()`,
`countPublishedWithoutCover()`/`findPublishedWithoutCover()`, `countPublishedWithoutExcerpt()`/`findPublishedWithoutExcerpt()`
и `countPublishedWithoutChapters()`/`findPublishedWithoutChapters()`. Все методы принимают необязательный
`?int $authorId` для скоупа редактора и возвращают первый подходящий материал для быстрых действий без сырого SQL.

`ArticleRepository::findRelatedPublished(int $articleId, array $categoryIds, int $limit = 3)` выбирает только
опубликованные статьи (`published()`), исключает текущую и сортирует по `published_at`/`id`. Если у статьи есть
категории, выборка ограничивается ими; без категорий возвращаются последние опубликованные материалы.

`ArticleRepository::findPreviousPublished()` и `findNextPublished()` возвращают соседей статьи в публичной ленте:
предыдущая — более старая, следующая — более новая. Учитываются только опубликованные статьи; при совпадении
`published_at` порядок определяется по `id`, а статьи с `published_at = NULL` считаются самыми старыми.

Репозитории не содержат SQL вручную — только Eloquent-запросы. Подробнее о постраничной
выборке: [Пагинация](pagination.md).
