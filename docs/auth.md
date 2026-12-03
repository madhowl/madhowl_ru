# Авторизация

Регистрация закрыта. Пользователи создаются только консольной командой; все авторизованные пользователи имеют доступ
к `/admin` как администраторы/авторы.

## Команда создания пользователя

```bash
php bin/create-user.php --email=admin@example.com --password='secret123' --name='Администратор'
```

Без аргументов команда читает `ADMIN_EMAIL`, `ADMIN_PASSWORD`, `ADMIN_NAME` из `.env`. Пароль должен быть не короче
8 символов, email приводится к нижнему регистру. Если пользователь с таким email уже существует, его имя и пароль
обновляются.

## Компоненты

- `App\Core\Session` — запуск сессии, cookie `HttpOnly`, `SameSite=Lax`, `Secure` при HTTPS, регенерация ID.
- `App\Core\Csrf` — токен в сессии, сравнение через `hash_equals()`.
- `App\Core\Flash` — одноразовые сообщения.
- `App\Services\AuthService`:
    - `attempt()` — проверка `password_verify()`, `password_needs_rehash()`, запись неудачной попытки;
    - `login()` / `logout()` — регенерация сессии;
    - `user()` / `check()` — текущий пользователь;
    - `isLocked()` — 5 неудачных попыток за 15 минут.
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

## Сессия и безопасность

- Пароли хранятся в `users.password_hash` (не `password`).
- После входа/выхода вызывается `session_regenerate_id(true)`.
- Cookie не доступна JavaScript; при HTTPS выставляется `Secure`.
- CSRF-токен выводится в каждом POST-форме как hidden-поле `_token`.
- При ошибке CSRF выбрасывается `ForbiddenException` и рендерится страница 403.
- Сообщение при неудачном входе не раскрывает, существует ли email.

## Проверка

```bash
# неавторизованный доступ
curl -I http://localhost:8000/admin          # 302 /login?redirect=%2Fadmin

# вход (сначала получить cookie и _token с /login)
curl -c cookies.txt http://localhost:8000/login
curl -b cookies.txt -c cookies.txt -d '_token=...&email=...&password=...' http://localhost:8000/login

# CSRF
curl -X POST -d 'email=a@b.c&password=x' http://localhost:8000/login   # 403
```
