# Авторизация

Регистрация закрыта. Пользователи создаются консольной командой, мастером `/install` или авторизованным
администратором в `/admin/users`; все авторизованные пользователи имеют доступ к `/admin` как администраторы/авторы
(ролей нет).

## Команда создания пользователя

```bash
php bin/create-user.php --email=admin@example.com --password='Vj7#mQ2pLx9a' --name='Администратор'
```

Без аргументов команда читает `ADMIN_EMAIL`, `ADMIN_NAME` из `.env`; пароль передавайте флагом `--password`, чтобы он не
остался в истории файла. Email приводится к нижнему регистру. Если пользователь с таким email уже существует, его имя
и пароль обновляются.

Пароль проверяется `App\Security\PasswordPolicy`:

- не короче 12 и не длиннее 72 байт;
- содержит хотя бы одну букву и одну цифру;
- не содержит управляющих символов;
- не входит в список распространённых паролей;
- не содержит локальную часть email и имя администратора.

Та же политика применяется в веб-мастере `/install`, CLI-установщике, формах создания/редактирования автора
`/admin/users` и смене пароля в `/admin/profile`. В профиле для смены пароля дополнительно требуется текущий пароль;
email хранится в нижнем регистре и уникален без учёта регистра. Правила удаления авторов (нельзя удалить себя,
последнего пользователя или автора с материалами) описаны в [admin.md](admin.md#авторы-и-профиль).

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
    - `isLocked()` / `retryAfter()` — блокировка по сессии и по файловому throttling;
    - успешный вход очищает счётчик `email + IP`.
- `App\Services\UserService` — CRUD авторов, нормализация и проверка уникальности email, хеширование пароля,
  обновление профиля с проверкой текущего пароля, запреты удаления себя, последнего пользователя и автора с
  материалами (статьи/книги, включая корзину).
- `App\Http\Middleware\AuthMiddleware` — защита группы `/admin`.
- `App\Http\Middleware\CsrfMiddleware` — глобальная проверка `_token` у `POST/PUT/PATCH/DELETE`.

## Маршруты

| Метод | URI | Действие |
|---|---|---|
| `GET` | `/login` | Форма входа; авторизованный пользователь перенаправляется на `/admin` |
| `POST` | `/login` | Проверка email/пароля, CSRF, безопасный `redirect` |
| `POST` | `/admin/logout` | Выход, доступен только авторизованному |

`redirect` принимается только как локальный путь, начинающийся с одного `/`; внешние и protocol-relative URL
отбрасываются.

Управление авторами (`/admin/users`) и профилем (`/admin/profile`) дополнительно защищено `AuthMiddleware` и CSRF;
подробности о формах, парольной политике и запретах удаления — в [admin.md](admin.md).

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
