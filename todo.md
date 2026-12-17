# План миграции: PDO DataMapper → Eloquent (illuminate/database standalone)

> **Статус:** исторический документ. Миграция на Eloquent выполнена; план оставлен для справки и не отражает
> текущие задачи. Актуальная документация — в [`docs/README.md`](docs/README.md).

## Исходное состояние

- Кастомный MVC: `league/container` + `league/route` + Twig, PHP 8.3. Laravel-скелета нет.
- `src/Mappers/{Article,Category,Tag,User}Mapper.php` — ручной PDO (гидрация в POPO, ручной `syncPivot`, транзакции).
- Модели `src/Models/*` — иммутабельные POPO с `DateTimeImmutable` и camelCase-свойствами.
- Схема (`sql/create.sql`) совпадает с конвенциями Eloquent: таблицы `articles`, `categories`, `tags`, `users`, пивоты `article_category` / `article_tag`, поля `created_at`/`updated_at`.
- Реальных потребителей мапперов нет: `ArticleRepository`/`FrontService` — пустые обёртки, в `bootstrap.php` только `dd()`.
- `src/bootstrap.php` сломан: содержит `dd()`, ссылки на несуществующие `FrontController`, `PostRepositoryInterface`, `ApplicationStrategy`, `Router`.
- `src/Core/Interfaces/MapperInterfaces.php` — невалидный интерфейс (тело методов, неимпортированный `Article`).

Выбранные решения: **illuminate/database standalone**, **модели становятся Eloquent-моделями**, **SQL-схему/сиды оставляем как есть**.

---

## Фаза 0. Предусловия

1. Composer: добавить `illuminate/database` (^12, PHP 8.2+).
   - Транзитивно подтянет `illuminate/support`, `collections`, `contracts`, `nesbot/carbon`, `doctrine/inflector` и др.
   - Опционально `illuminate/pagination` — только если нужен `->paginate()` вместо ручного `limit/offset`.
2. Проверить отсутствие конфликтов с `symfony/*` (dev `var-dumper ^7.4`) — совместимо.
3. Зафиксировать целевые БД: MySQL (основная) и SQLite (fallback). Обе должны работать.

**Команда:** `composer require illuminate/database:^12.0`
Если нужна пагинация: `composer require illuminate/pagination:^12.0`

---

## Фаза 1. Инициализация Eloquent (Capsule) в bootstrap

Создать `src/Core/Database.php` — фабрику, возвращающую настроенный `Capsule`.

Логика (перенос текущей из `bootstrap.php:24-63`):
- Читать `$_ENV['DB_CONNECTION']` (`mysql`|`sqlite`).
- **mysql:** `driver=mysql`, host/port/database/username/password, `charset=utf8mb4`, `collation=utf8mb4_unicode_ci`.
- **sqlite:** `driver=sqlite`, `database=<абсолютный путь>`, `foreign_key_constraints=true` (замена `PRAGMA foreign_keys=ON`). Сохранить текущую логику преобразования относительного пути в абсолютный (`bootstrap.php:38-41`).
- `$capsule->setAsGlobal(); $capsule->bootEloquent();`
- Для SQLite при необходимости выполнить `PRAGMA journal_mode=WAL; synchronous=NORMAL; busy_timeout=5000;` через `$capsule->getConnection()->statement(...)` после boot.

Затем в `src/bootstrap.php`:
- Удалить регистрацию `PDO::class` (`bootstrap.php:24-63`) и `dd()` (`bootstrap.php:68-71`).
- Зарегистрировать в `league/container`:
  - `Capsule::class` (shared, через фабрику),
  - `Illuminate\Database\ConnectionInterface::class` => `$capsule->getConnection()` (shared),
  - `ArticleRepository::class` (и остальные репозитории по мере появления).
- Почистить/заглушить сломанные строки `FrontController`/`PostRepositoryInterface` (`bootstrap.php:73-81`), чтобы файл не падал.
- (Опционально) Для идиоматичного `DB::transaction()`: `Facade::setFacadeApplication($container)` + зарегистрировать `db` => `$capsule`. Иначе использовать `Capsule::connection()->transaction()` / `Model::getConnectionResolver()`.

**Файлы:** `src/Core/Database.php` (new), `src/bootstrap.php` (rewrite DB-части).

---

## Фаза 2. Преобразование моделей в Eloquent

Заменить POPO-конструкторы на наследование `Illuminate\Database\Eloquent\Model`.

### `src/Models/Article.php`
```php
final class Article extends Model
{
    protected $fillable = ['author_id','title','slug','excerpt','content','cover_path','status','published_at'];
    protected $casts = [
        'status' => ArticleStatus::class,
        'published_at' => 'datetime',
    ];
    public function author(): BelongsTo { ... }
    public function categories(): BelongsToMany {
        return $this->belongsToMany(Category::class, 'article_category', 'article_id', 'category_id');
    }
    public function tags(): BelongsToMany {
        return $this->belongsToMany(Tag::class, 'article_tag', 'article_id', 'tag_id');
    }
    public function scopePublished(Builder $q): Builder {
        return $q->where('status', ArticleStatus::Published->value)
                 ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()));
    }
}
```

### `Category`, `Tag`
- `$fillable` под свои поля; `articles()` — `belongsToMany` (те же пивоты).

### `User`
- `$fillable = ['name','email','password_hash']`;
- `protected $hidden = ['password_hash'];`
- `articles()` — `hasMany(Article::class, 'author_id')`.
- **Важно:** поле пароля здесь `password_hash`, а не стандартное `password` — не использовать встроенную auth-логику Laravel без адаптации.

### Общие моменты
- `$keyType = 'int'`, `$incrementing = true` (bigint unsigned влезает в int PHP).
- `$timestamps = true`, формат по умолчанию `Y-m-d H:i:s` совпадает с БД.
- Имена таблиц уже соответствуют конвенции, `$table` задавать не обязательно.
- **Ломающее изменение:** `DateTimeImmutable` → `Illuminate\Support\Carbon`; camelCase-свойства исчезают (`authorId`→`author_id`, `coverPath`→`cover_path`, `categoryIds`/`tagIds` → отношения).
- `ArticleStatus` enum оставить, использовать как cast.

**Файлы:** `src/Models/Article.php`, `Category.php`, `Tag.php`, `User.php` (rewrite).

---

## Фаза 3. Репозитории вместо мапперов

Удалить `src/Mappers/*` и невалидный `src/Core/Interfaces/MapperInterfaces.php`.

`src/Repositories/ArticleRepository.php` — тонкая обёртка над Eloquent (сохраняем DI-границу, но без ручного SQL):

| Старый метод (`ArticleMapper`) | Новый (Eloquent) |
|---|---|
| `findById($id)` | `Article::with(['categories','tags','author'])->find($id)` |
| `findPublishedBySlug($slug)` | `Article::published()->where('slug',$slug)->first()` |
| `findPublishedPaginated($limit,$offset)` | `Article::published()->orderByDesc('published_at')->orderByDesc('id')->forPage(...)->get()` или `->paginate($perPage)` |
| `countPublished()` | `Article::published()->count()` |
| `save($article)` | `Capsule::connection()->transaction(fn () => [ $article->save(), $article->categories()->sync($ids), $article->tags()->sync($ids) ])` |
| `delete($article)` | `$article->delete()` (пивоты — по `ON DELETE CASCADE`) |

- Аналогично `CategoryRepository`, `TagRepository`, `UserRepository` (простые `findBySlug`, `all`, `save`, `delete`).
- `syncPivot`/`fetchRelationIds`/`hydrate` больше не нужны — удаляются.
- Сохранить/обновить сигнатуры под модели и `Collection`; потребителей сейчас нет, поэтому можно вернуть Eloquent-`Collection`.
- `save()` семантика: ActiveRecord `save()` + `sync()`; при необходимости явного создания — `new Article($attrs)->save()`.

**Файлы:** `src/Repositories/*` (rewrite), `src/Mappers/*` (delete), `src/Core/Interfaces/MapperInterfaces.php` (delete).

---

## Фаза 4. Сервисы/контроллеры/шаблоны

- `src/Services/FrontService.php` — заменить тип зависимости на репозиторий (структурно без изменений).
- `src/Controllers/HomeController.php` — без изменений.
- Шаблоны Twig сейчас статичные — изменений не требуют.

---

## Фаза 5. Совместимость схемы и данных

Проверить на реальной БД (MySQL) и на `storage/database.sqlite`:
1. `status` читается как `ArticleStatus` (cast), в запросах использовать `->value`.
2. `published_at IS NULL OR published_at <= now()` — портируемая замена MySQL `NOW()` (важно для SQLite).
3. Пивоты: `article_category`/`article_tag` — имена совпадают с конвенцией `belongsToMany`.
4. Timestamps: у всех таблиц есть `created_at`/`updated_at`, `$timestamps=true` корректно.
5. Уникальные ключи (`slug`, `email`) — на стороне БД, Eloquent не мешает.
6. `article.id bigint unsigned` ↔ PHP int — ок для текущих объёмов.
7. SQLite: `foreign_key_constraints=true`, WAL-прагмы сохранены.

---

## Фаза 6. Верификация

1. `composer require ...` без конфликтов; `composer dump-autoload`.
2. Синтаксис: `php -l` по изменённым файлам (или `find src -name '*.php' -exec php -l {} \;`).
3. Стиль: `vendor/bin/php-cs-fixer fix --dry-run --diff` (правила `@PER-CS`, strict types).
4. Smoke-проверка (временный скрипт, не коммитить):
   - bootstrap → получить Capsule → `Article::query()->count()`,
   - `Article::published()->first()`, проверить `$a->status instanceof ArticleStatus`,
   - `$a->categories`, `$a->tags`, `$a->author` загружаются,
   - создать/сохранить/удалить статью с `sync()` внутри транзакции,
   - прогон на MySQL и SQLite (переключение `.env`).
5. Запустить приложение (`public/index.php` / router) — убедиться, что bootstrap не падает.

---

## Риски и митигация

| Риск | Митигация |
|---|---|
| Смена типа дат (`DateTimeImmutable`→`Carbon`) | Carbon реализует `DateTimeInterface`; при строгих сигнатурах — аксессоры/адаптеры. |
| Пропали camelCase-свойства и `categoryIds`/`tagIds` | Потребителей пока нет; для будущих — `Attribute`-аксессоры или отношения. |
| Сломанный `bootstrap.php` (dd, несуществующие классы) | Почистить в Фазе 1. |
| SQLite-специфика (PRAGMA, `NOW()`) | `foreign_key_constraints`, `now()` на стороне PHP; сохранение WAL-прагм. |
| Bigint unsigned > PHP int на очень больших id | Для проекта неактуально; при необходимости `$keyType='string'`. |
| Потеря ручных транзакций в `save()` | Обернуть `save+sync` в `Connection::transaction()`. |
| Массовое присваивание | Явный `$fillable`, не `$guarded=[]`. |

**Порядок отката:** миграция аддитивна на уровне БД (схема не меняется), поэтому откат = `git revert` + `composer remove illuminate/database`; данные не затрагиваются.

---

## Итоговый чек-лист файлов

- [x] `composer.json` / `composer.lock` — добавить `illuminate/database` (+опц. pagination).
- [x] `src/Core/Database.php` — new (Capsule-фабрика).
- [x] `src/bootstrap.php` — убрать PDO/dd, подключить Capsule, зарегистрировать репозитории, починить сломанные ссылки.
- [x] `src/Models/Article.php`, `Category.php`, `Tag.php`, `User.php` — Eloquent-модели + отношения + casts/scopes.
- [x] `src/Repositories/ArticleRepository.php` (+ Category/Tag/User) — на Eloquent.
- [x] `src/Mappers/*`, `src/Core/Interfaces/MapperInterfaces.php` — удалить.
- [x] `sql/*` — без изменений.
- [x] Проверки: composer, `php -l`, php-cs-fixer, smoke на MySQL и SQLite.

## Статус выполнения

Миграция выполнена. Smoke-проверки прошли на MySQL (`countPublished=105`, отношения и CRUD работают) и SQLite (временная БД, CRUD и каскадное удаление работают). Замечание: глобальный хелпер `now()` недоступен в standalone `illuminate/database` — в скоупе используется `Illuminate\Support\Carbon::now()`.

