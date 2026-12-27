# Книги и учебники

## Сущности и модель данных

- `Book` (`books`) — книга или учебник. Общие поля: `type` (`book` | `textbook`, enum `BookType`),
  `author_id`, `title`, `slug`, `subtitle`, `annotation`, `cover_path`, `status` (`draft` | `published` | `archived`,
  enum `BookStatus`), `published_at`, `sort_order`, `meta_description` (до 512 символов), timestamps и
  `deleted_at` (`SoftDeletes`). Отдельных полей для учебников сверх этих нет.
- `BookChapter` (`book_chapters`) — HTML-глава книги: `book_id` (`ON DELETE CASCADE`), `title`, `slug`, `content`,
  `sort_order`, timestamps и `deleted_at` (`SoftDeletes`). Собственных статусов и дат публикации у глав нет:
  они наследуют видимость книги.
- `Book::scopePublished()` выбирает `status = published` и (`published_at IS NULL` или `published_at <= now()`).
  Глобальный scope `SoftDeletes` скрывает корзину.
- `Book::isLive()`/`isScheduled()` различают опубликованную книгу и запланированную публикацию в будущем.
- Уникальность `slug` книги проверяется репозиторием среди активных записей. У главы `slug` уникален в пределах
  активных глав книги. При восстановлении из корзины конфликтный slug получает суффикс (`-2`, `-3`, …) и
  сообщение во flash.

Публичная видимость: если книга в `draft`, `archived`, удалена в корзину или дата публикации в будущем, скрыты и
карточка книги, и все её главы. Опубликованная книга без глав невозможна: `BookService::canPublish()` проверяет
наличие активной главы, а `Admin\BookController` не даёт сохранить статус `published` без глав.

## Публичные страницы

| Метод | URI | Назначение |
|---|---|---|
| `GET` | `/books` | Каталог опубликованных книг и учебников с пагинацией по 9 и фильтром `?type=book\|textbook` |
| `GET` | `/books/{slug}` | Карточка книги: обложка, тип, автор, аннотация, оглавление и кнопка «Читать с первой главы» |
| `GET` | `/books/{bookSlug}/chapters/{chapterSlug}` | Глава: HTML-контент, хлебные крошки, оглавление, навигация «предыдущая/следующая» |

- Для скрытых, удалённых, несуществующих книг и глав выбрасывается `NotFoundException` → 404.
- Маршрут главы (`/books/{bookSlug}/chapters/{chapterSlug}`) регистрируется в `bootstrap.php` выше
  `/books/{slug}`, чтобы не конфликтовать с динамическим slug книги.
- Шаблоны: `templates/pages/books/index.html.twig`, `show.html.twig`, `chapter.html.twig`; партиалы
  `templates/partials/book-card.html.twig`, `book-toc.html.twig`, `book-chapter-navigation.html.twig`.
- На странице главы подключаются локальный Prism и `article.js` (подсветка кода, копирование, прогресс чтения),
  в оглавлении активна текущая глава.
- Пункт «Книги» находится в верхнем меню (`nav`) и футере (`footer_links`) в `config/site.php`; в админке —
  пункт `admin_nav` с ключом `books`.

## SEO и карта сайта

- `SeoService::forBook()` формирует canonical, Open Graph/Twitter, хлебные крошки и JSON-LD `Book`
  (`alternativeHeadline` из `subtitle`, `datePublished`/`dateModified`).
- `SeoService::forBookChapter()` формирует метаданные главы и JSON-LD `Chapter` с `isPartOf` → `Book` и
  датами публикации/обновления.
- Описание книги берётся из `annotation`, затем `subtitle`, затем `meta_description`; описание главы — из
  очищенного от тегов `content` (до 200 символов).
- `/sitemap.xml` включает `/books`, все опубликованные книги и их главы с `lastmod`. Черновики, архив,
  запланированные и удалённые книги в карту не попадают.

## Поиск и RSS

- `GET /search` ищет по опубликованным статьям, опубликованным книгам и главам опубликованных книг через
  `SearchRepository::paginatePublished()`. Подробнее — в [search.md](search.md).
- `/rss` и `/rss.xml` включают статьи, опубликованные книги и их главы с общим лимитом 20 записей. Подробнее —
  в [rss.md](rss.md).

## Админка

| Метод | URI | Назначение |
|---|---|---|
| `GET` | `/admin/books` | Список книг: поиск, фильтры `type`, `status` (включая `scheduled`), автор, даты, сортировка, `per_page` и `trashed=1` |
| `GET` | `/admin/books/create` | Форма новой книги |
| `POST` | `/admin/books` | Создание книги |
| `POST` | `/admin/books/bulk` | Массовые действия над книгами (публикация, снятие, корзина, восстановление, окончательное удаление) |
| `GET` | `/admin/books/{id}/edit` | Редактирование книги |
| `GET` | `/admin/books/{id}/preview` | Предпросмотр книги в публичном шаблоне (`noindex,nofollow`, без учёта просмотра) |
| `POST` | `/admin/books/{id}` | Обновление книги |
| `POST` | `/admin/books/{id}/publish` | Публикация книги (нужны главы) |
| `POST` | `/admin/books/{id}/unpublish` | Снятие с публикации (в черновик) |
| `POST` | `/admin/books/{id}/delete` | Мягкое удаление книги и её глав в корзину |
| `POST` | `/admin/books/{id}/restore` | Восстановление книги и её глав |
| `POST` | `/admin/books/{id}/force-delete` | Окончательное удаление книги и глав |
| `GET` | `/admin/books/{bookId}/chapters` | Список глав книги; `?trashed=1` — корзина глав |
| `GET` | `/admin/books/{bookId}/chapters/create` | Форма новой главы |
| `POST` | `/admin/books/{bookId}/chapters` | Создание главы |
| `GET` | `/admin/books/{bookId}/chapters/{id}/edit` | Редактирование главы |
| `GET` | `/admin/books/{bookId}/chapters/{id}/preview` | Предпросмотр главы в публичном шаблоне (`noindex,nofollow`, без учёта просмотра) |
| `POST` | `/admin/books/{bookId}/chapters/{id}` | Обновление главы |
| `POST` | `/admin/books/{bookId}/chapters/{id}/delete` | Мягкое удаление главы в корзину |
| `POST` | `/admin/books/{bookId}/chapters/{id}/restore` | Восстановление главы |
| `POST` | `/admin/books/{bookId}/chapters/{id}/force-delete` | Окончательное удаление главы |

- Поля формы книги: тип (`book`/`textbook`), заголовок, slug (автогенерация `Str::slug()`, уникальность с
  суффиксом), подзаголовок, аннотация, meta description, статус, дата/время публикации, порядок сортировки и
  обложка (загрузка файлом или выбор из медиатеки). Форма использует TinyMCE-паттерн `article-cover.js` и
  модальное окно медиатеки.
- Форма главы: заголовок, slug, `sort_order`, HTML-контент в TinyMCE с медиатекой (та же связка
  `article-editor.js`/`articleForm`/`content`, что у статей). Контент очищается `ContentSanitizer` при создании и
  обновлении.
- `BookService::nextSortOrder()` предлагает следующий порядок для новой главы; сортировка глав — `sort_order`, затем
  `id`.
- Публикация/снятие с публикации доступны кнопками в списке и форме; попытка опубликовать книгу без глав
  возвращает flash-ошибку без смены статуса.
- Нельзя удалить последнюю активную главу опубликованной книги — выводится flash-ошибка.
- В корзине книг доступны «Восстановить» и «Удалить окончательно» с подтверждением через `data-confirm`
  (`confirm-actions.js`); аналогично для глав в корзине книги.
- Мягкое удаление книги каскадно помечает её главы; восстановление возвращает книгу и главы; окончательное
  удаление удаляет строки книги и глав каскадом внешнего ключа.
- Все маршруты находятся в группе `/admin` под `AuthMiddleware`/`CsrfMiddleware`; формы отправляются методом
  `POST` с `_token`. Массовые действия списка книг отправляются на `POST /admin/books/bulk` с выбранными `ids[]`,
  проверяют правила публикации для каждой книги и возвращают на исходные фильтры.
- Предпросмотр книги и главы (`GET /admin/books/{id}/preview`,
  `GET /admin/books/{bookId}/chapters/{id}/preview`) рендерит публичные шаблоны с баннером, `noindex,nofollow`
  и навигацией по административным предпросмотрам; просмотры не учитываются, а кнопки предпросмотра есть в
  списках и формах редактирования.

## Обложки и медиатека

- `BookCoverService` принимает JPEG, PNG и WebP до 2 МБ, до 12 000 px по стороне и 40 млн пикселей, обрезает
  изображение по центру под портрет 600×900 и кодирует в JPEG (`ImageOptimizationService`, до 512 КБ) в
  `public/images/posts/books/{24hex}.jpg`.
- При замене или удалении обложки автоматически сгенерированный файл удаляется только если на него больше никто
  не ссылается (`MediaReferenceService::countUsages('covers', …)`). Файлы, выбранные из медиатеки вручную, не
  удаляются.
- Медиатека учитывает `books.cover_path` и `book_chapters.content` (включая записи в корзине через
  `withTrashed()`): использование файлов, переименование/перемещение файлов и папок обновляют ссылки в книгах и
  главах, а удаление используемого файла блокируется сообщением о количестве материалов.
- При окончательном удалении книги её сгенерированная обложка удаляется только при отсутствии других ссылок;
  файлы из контента глав не удаляются без проверки использования.

## Очистка HTML

`php bin/sanitize-content.php --dry-run` и `--apply` обрабатывают не только `Article::content` и `Page::content`,
но и `BookChapter::content`, включая мягко удалённые главы (`BookChapter::withTrashed()`). В отчёте появляются
счётчик `главы: …` и пометка `(в корзине)` у идентификаторов удалённых глав. `--apply` обновляет только
изменённые записи и не меняет `updated_at`.

## Проверки

- `composer check` (включая новые тесты `BookRepositoryTest`, `BookCoverServiceTest`, `AdminBookHttpTest`,
  `PublicBookHttpTest`, `SearchHttpTest`, `MediaReferenceServiceTest` и обновлённые `RssFeedTest`,
  `SanitizeContentCommandTest`, `SeoServiceTest`).
- Smoke: `/books`, фильтр `/books?type=book`, карточка опубликованной книги, глава, оглавление и навигация.
- Smoke админки: создание черновика без глав → публикация запрещена → добавить главу → опубликовать →
  удалить в корзину → восстановить → окончательно удалить.
- Smoke поиска и RSS: запрос по книге/главе в `/search`, наличие книги и главы в `/rss` и `/rss.xml`.
- Smoke `sitemap.xml`: `/books`, опубликованные книги и главы присутствуют, черновики — нет.
