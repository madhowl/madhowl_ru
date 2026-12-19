# Безопасность

На этой странице собраны механизмы защиты, которые работают в приложении, и настройки, которые нужно проверить
при развёртывании.

## HTTP-заголовки

`App\Core\SecurityHeaders` формирует nonce и набор заголовков, а `public/index.php` добавляет их ко всем ответам,
включая ошибки 404/403/500.

| Заголовок | Значение |
|---|---|
| `Content-Security-Policy` | `default-src 'self'`; `script-src 'self' 'nonce-…'`; `style-src 'self' 'unsafe-inline'`; `img-src 'self' data: blob:`; `frame-ancestors 'self'`; `object-src 'none'`; `base-uri 'self'`; `form-action 'self'` |
| `X-Content-Type-Options` | `nosniff` |
| `X-Frame-Options` | `SAMEORIGIN` |
| `Referrer-Policy` | `strict-origin-when-cross-origin` |
| `Permissions-Policy` | `camera=(), microphone=(), geolocation=(), payment=(), usb=()` |
| `Strict-Transport-Security` | `max-age=<HSTS_MAX_AGE>` только при HTTPS и положительном значении |

Особенности CSP:

- inline-скрипты допускаются только с nonce текущего запроса; шаблоны получают его как `csp_nonce`;
- inline-обработчики (`onclick`, `onsubmit`) запрещены — вместо них используются `addEventListener`
  (`public/assets/js/confirm-actions.js` и обработчики в `public/assets/js/article-editor.js`);
- `style-src 'unsafe-inline'` остаётся обязательным для TinyMCE, поэтому строгий CSP без inline-стилей невозможен;
- `unsafe-eval` не выдаётся.

`HSTS_MAX_AGE` задаётся в секундах. По умолчанию `0` — заголовок не отправляется. Включайте HSTS только после
того, как сайт стабильно работает по HTTPS: значение `31536000` подходит для боевого домена.

## Экранирование и санитизация HTML

- Twig работает с `autoescape` (HTML), поэтому обычные поля экранируются автоматически.
- HTML статей, статических страниц и глав книг — доверенный ввод только для авторизованного администратора,
  но перед сохранением он очищается `App\Services\ContentSanitizer` на базе `symfony/html-sanitizer`.
- Разрешены заголовки, абзацы, списки, таблицы, ссылки, изображения, `figure`/`figcaption`, `pre`/`code`
  и другие безопасные элементы. Удаляются `script`, `style`, `iframe`, `object`, `embed`, `form`, inline-обработчики
  и `javascript:`-ссылки.
- Санитизация выполняется в `Admin\ArticleController::fill()`, `Admin\PageController::fill()` и
  `Admin\BookChapterController::fill()` при создании и обновлении записей. Изображения медиатеки и внешние
  `https`-ссылки сохраняются.
- Старый контент статей, страниц и глав книг (включая мягко удалённые главы) можно проверить и очистить
  командой:

```bash
php bin/sanitize-content.php --dry-run   # только отчёт
php bin/sanitize-content.php --apply     # перезаписать статьи, страницы и главы
```

Команда обновляет `content` только у статей, страниц и глав, где санитайзер изменил разметку. Главы выбираются
через `BookChapter::withTrashed()`, чтобы очистить и лежащие в корзине; в отчёте у них стоит пометка
`(в корзине)`. Перед `--apply` сделайте резервную копию БД.

## Безопасные редиректы

Параметр `redirect` на странице входа принимается только как локальный путь: один ведущий `/`, без `//`, `\`,
управляющих символов и абсолютных URL. Проверка вынесена в `App\Security\RedirectValidator` и покрыта тестами.
Внешние и protocol-relative адреса отбрасываются, пользователь попадает на `/admin`.

## Ограничение попыток входа

`App\Core\LoginThrottle` хранит счётчики в файлах `storage/cache/throttle/` (flock, без БД) и учитывает два ключа:

- `email + IP` — 5 неудачных попыток за 15 минут;
- `IP` — 25 неудачных попыток за 15 минут (защита от перебора по разным email).

Дополнительно `AuthService` ведёт счётчик в сессии. При блокировке:

- `POST /login` возвращает `429` и заголовок `Retry-After` в секундах;
- сообщение показывает, через сколько минут можно повторить попытку;
- успешный вход очищает счётчик `email + IP`;
- старые попытки игнорируются, а файл счётчика очищается при следующей неудачной попытке; отдельная cron-задача
  не нужна.

Каталог `storage/cache/throttle/` должен быть доступен веб-серверу на запись. Пароль и email в счётчиках
хранятся только в виде хеша ключа.

## Пароли и сессии

- Пароли хранятся в `users.password_hash`, проверяются `password_verify()` и перехешируются при необходимости.
- `App\Security\PasswordPolicy` требует не менее 12 символов, хотя бы одну букву и одну цифру, запрещает
  распространённые пароли, управляющие символы, часть email и имя администратора. Политика применяется в
  `bin/create-user.php`, мастере `/install`, CLI-установщике, формах `/admin/users` и смене пароля в `/admin/profile`.
  Смена пароля в профиле требует текущий пароль; при создании/редактировании автора и в профиле новый пароль
  подтверждается повторным вводом.
- Cookie сессии: `HttpOnly`, `SameSite=Lax`, `Secure` при HTTPS.
- `SESSION_SECURE=auto` (по умолчанию) определяет HTTPS через `RequestContext`; `1`/`0` принудительно включают или
  отключают `Secure`.
- `TRUST_PROXY=1` нужен только за доверенным reverse proxy (например, балансировщиком): тогда учитываются
  `X-Forwarded-Proto` и `X-Forwarded-For`. На shared-хостинге без прокси оставьте `0`, иначе клиент сможет подделать
  IP и обойти throttling.
- После входа и выхода выполняется `session_regenerate_id(true)`, CSRF-токен обязателен для всех небезопасных
  методов.

## Загрузка файлов

- Принимаются только JPEG, PNG и WebP; MIME проверяется через `finfo`, размеры — через `getimagesizefromstring()`.
- Обложка статьи: до 2 МБ (проверяется и фактический размер содержимого), максимум 12 000 px по стороне и
  40 млн пикселей, затем перекодирование GD в JPEG 1360×480 с подбором качества до 512 КБ. Обложка книги
  (`BookCoverService`) проходит те же ограничения и перекодируется в портретный JPEG 600×900 до 512 КБ в
  `public/images/posts/books/`.
- Изображения статьи: до 5 МБ, максимум 12 000 px по стороне и 40 млн пикселей, уменьшение до 1920 px и
  оптимизация веса до 1 МБ (JPEG/WebP — подбор качества, крупный PNG — сжатие или перекодирование в WebP).
- Имена файлов генерируются сервером, обход каталогов и символические ссылки запрещены.
- В `public/uploads/` и `public/images/` лежат `.htaccess`, которые отключают листинг и исполнение PHP/PHAR.
  Это дополнение к проверкам приложения, а не замена им.

## Установщик

- Веб-мастер доступен только по HTTPS (исключение — `localhost`/`127.0.0.1`).
- Вход защищён ключом `storage/install.key`: файл создаётся вручную или командой `php bin/install-key.php`,
  веб-установщик не создаёт его сам. Сравнение — `hash_equals()`.
- Установщик использует отдельную сессию `mvc_install` с CSRF-токеном и собственным cookie.
- `install/.htaccess` запрещает прямой доступ к файлам каталога; вход только через `/install`.
- После успешной установки создаётся `storage/installed.lock`, а ключ удаляется. Повторный запуск мастера
  блокируется, пока lock-файл существует.
- После установки удалите каталог `install/` с сервера.

## Веб-сервер и файлы проекта

Поддерживаются два варианта docroot:

1. **docroot = `public/`** (рекомендуется). Используется `public/.htaccess`; корневой `.htaccess` не участвует.
2. **docroot = корень проекта**. Работает корневой `.htaccess`: он направляет запросы в `public/index.php`,
   отдаёт статику из `public/` и закрывает `src`, `config`, `storage`, `sql`, `bin`, `docs`, `tests`, `vendor`,
   `.env`, `composer.*` и другие служебные файлы.

Дополнительно:

- `bin/db-init.php` и `bin/create-user.php` отказываются работать через веб-сервер (`PHP_SAPI !== 'cli'`);
- `make_covers.php` удалён из репозитория;
- `.env` не должен попадать в git и в публичный каталог; права — `600`;
- `APP_DEBUG=false` на боевом сайте, иначе Whoops покажет стектрейс и переменные окружения;
- `robots.txt` закрывает `/admin`, `/login`, `/coming-soon` и `/install`.

## Чек-лист развёртывания

1. Пройти мастер `/install` или `php install/install.php`, затем удалить каталог `install/`.
2. `APP_DEBUG=false`, `APP_URL` с `https://`.
3. `TRUST_PROXY=0`, если нет доверенного прокси.
4. `SESSION_SECURE=auto` (или `1` при HTTPS).
5. `HSTS_MAX_AGE=31536000` после проверки HTTPS.
6. `chmod 600 .env`; каталоги `storage/cache/`, `storage/logs/`, `public/images/posts/`,
   `public/uploads/editor/`, `public/uploads/thumbs/` доступны на запись.
7. Веб-сервер отдаёт статику напрямую и не исполняет файлы из `public/uploads/`.
8. Проверить `curl -I https://example.com/`: CSP, `X-Content-Type-Options`, `Referrer-Policy`,
   `Permissions-Policy` и (при HTTPS) HSTS.
9. Создать администратора с паролем по политике: `php bin/create-user.php --email=…`.
10. Прогнать `composer check` и `php bin/sanitize-content.php --dry-run` на копии боевой БД.
