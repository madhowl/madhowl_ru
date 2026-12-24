# Авторизация

Регистрация закрыта. Пользователи создаются консольной командой, мастером `/install` или администратором в
`/admin/users`. У пользователя есть роль `admin` (администратор, по умолчанию для существующих и новых записей) или
`editor` (редактор). Обе роли имеют доступ к `/admin`, но разделы `/admin/users*`, `/admin/settings*`,
`/admin/system*`, `/admin/redirects*` и `/admin/audit*` доступны только `admin` (`AdminOnlyMiddleware` возвращает
`403`, `AdminNavigation::filter()` скрывает пункты меню для `editor`).

## Команда создания пользователя

```bash
php bin/create-user.php --email=admin@example.com --password='Vj7#mQ2pLx9a' --name='Администратор'
php bin/create-user.php --email=editor@example.com --password='Vj7#mQ2pLx9a' --name='Редактор' --role=editor
```

Без аргументов команда читает `ADMIN_EMAIL`, `ADMIN_NAME` из `.env`; пароль передавайте флагом `--password`, чтобы он не
остался в истории файла. Email приводится к нижнему регистру. Если пользователь с таким email уже существует, его имя,
пароль и роль обновляются. `--role` принимает `admin` (по умолчанию) или `editor`; другое значение завершает команду
ошибкой. Понизить единственного администратора нельзя.

Пароль проверяется `App\Security\PasswordPolicy`:

- не короче 12 и не длиннее 72 байт;
- содержит хотя бы одну букву и одну цифру;
- не содержит управляющих символов;
- не входит в список распространённых паролей;
- не содержит локальную часть email и имя администратора.

Та же политика применяется в веб-мастере `/install`, CLI-установщике, формах создания/редактирования автора
`/admin/users` и смене пароля в `/admin/profile`. В профиле для смены пароля дополнительно требуется текущий пароль;
email хранится в нижнем регистре и уникален без учёта регистра. Правила удаления авторов и управления ролями
(нельзя удалить себя, последнего пользователя, последнего администратора или автора с материалами; нельзя понизить
единственного администратора) описаны в [admin.md](admin.md#авторы-и-профиль). Журнал действий — в
[security.md](security.md#журнал-действий-администраторов).

## Компоненты

- `App\Core\Session` — запуск сессии, cookie `HttpOnly`, `SameSite=Lax`, `Secure` при HTTPS (или принудительно через
  `SESSION_SECURE`), регенерация ID.
- `App\Core\RequestContext` — определение HTTPS и IP клиента; `X-Forwarded-*` учитываются только при `TRUST_PROXY=1`.
- `App\Core\LoginThrottle` — файловые счётчики неудачных попыток: 5 на `email + IP` и 25 на IP за 15 минут.
- `App\Core\Csrf` — токен в сессии, сравнение через `hash_equals()`.
- `App\Core\Flash` — одноразовые сообщения.
- `App\Services\AuthService`:
    - `attempt()` — проверка `password_verify()`, `password_needs_rehash()`, запись неудачной попытки;
    - `login()` / `logout()` — регенерация сессии;
    - `user()` / `check()` — текущий пользователь;
    - `isAdmin()` — проверка роли `admin` текущего пользователя;
    - `isLocked()` / `retryAfter()` — блокировка по сессии и по файловому throttling;
    - успешный вход очищает счётчик `email + IP`.
- `App\Services\UserService` — CRUD авторов с ролью (`UserRole`), нормализация и проверка уникальности email,
  хеширование пароля, обновление профиля с проверкой текущего пароля, запреты удаления себя, последнего пользователя,
  последнего администратора и автора с материалами (статьи/книги, включая корзину), а также понижение последнего
  администратора.
- `App\Services\AdminActionService` — запись операций в `admin_actions` (с очисткой подписи от HTML и секретов),
  фильтрация/пагинация, экспорт выборки и подсчёт/удаление старых записей по сроку хранения; `App\Filters\AuditLogFilter`
  разбирает и нормализует параметры фильтров журнала, `App\Services\AdminActionCleanupTask` пишет маркер cron-задачи
  для `bin/cleanup-admin-actions.php`.
- `App\Http\Middleware\AuthMiddleware` — защита группы `/admin`.
- `App\Http\Middleware\AdminOnlyMiddleware` — ограничение admin-only разделов ролью `admin` (иначе `403`).
- `App\Http\Middleware\CsrfMiddleware` — глобальная проверка `_token` у `POST/PUT/PATCH/DELETE`.

## Маршруты

| Метод | URI | Действие |
|---|---|---|
| `GET` | `/login` | Форма входа; авторизованный пользователь перенаправляется на `/admin` |
| `POST` | `/login` | Проверка email/пароля, CSRF, безопасный `redirect` |
| `POST` | `/admin/logout` | Выход, доступен только авторизованному |
| `GET` | `/admin/audit` | Журнал действий, доступен только роли `admin` |
| `GET` | `/admin/audit/export` | CSV-экспорт журнала действий с фильтрами, доступен только роли `admin` |

`redirect` принимается только как локальный путь, начинающийся с одного `/`; внешние и protocol-relative URL
отбрасываются.

Управление авторами (`/admin/users`), настройками, системой, редиректами и журналом действий дополнительно защищено
`AuthMiddleware`, `AdminOnlyMiddleware` и CSRF; профиль (`/admin/profile`) доступен обеим ролям. Подробности о формах,
ролях, парольной политике и запретах удаления — в [admin.md](admin.md).

## Сессия и безопасность

- Пароли хранятся в `users.password_hash` (не `password`).
- После входа/выхода вызывается `session_regenerate_id(true)`.
- Cookie не доступна JavaScript; при HTTPS выставляется `Secure`. Значения `SESSION_SECURE`:
  `auto` (по умолчанию), `1` — всегда `Secure`, `0` — никогда (только для локальной отладки).
- CSRF-токен выводится в каждом POST-форме как hidden-поле `_token`.
- При ошибке CSRF выбрасывается `ForbiddenException` и рендерится страница 403.
- Сообщение при неудачном входе не раскрывает, существует ли email.
- После 5 неудачных попыток `POST /login` отвечает `429 Too Many Requests` с заголовком `Retry-After`; блокировка
  действует и после сброса cookie, так как счётчик хранится на сервере.
- Подробнее о заголовках, санитизации и чек-листе развёртывания — в [security.md](security.md).

## Проверка

```bash
# неавторизованный доступ
curl -I http://localhost:8000/admin          # 302 /login?redirect=%2Fadmin

# вход (сначала получить cookie и _token с /login)
curl -c cookies.txt http://localhost:8000/login
curl -b cookies.txt -c cookies.txt -d '_token=...&email=...&password=...' http://localhost:8000/login

# CSRF
curl -X POST -d 'email=a@b.c&password=x' http://localhost:8000/login   # 403

# Блокировка: после 5 неверных паролей — 429 и Retry-After
for i in 1 2 3 4 5; do
  curl -s -o /dev/null -w '%{http_code}\n' -b cookies.txt -d '_token=...&email=...&password=wrong' \
    http://localhost:8000/login
done
```
