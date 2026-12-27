# Установка

Для shared-хостинга (в том числе Beget) есть пошаговый установщик: он проверяет окружение, создаёт `.env`, таблицы,
администратора и при необходимости демо-контент. Установщик работает в двух режимах — веб (`/install`) и CLI.

## Требования

- PHP 8.3+ с расширениями `pdo`, `pdo_mysql` или `pdo_sqlite`, `dom`, `gd`, `fileinfo`, `mbstring`, `session`, `json`,
  `zip`; для поворота JPEG-превью по EXIF рекомендуется `exif` (без него превью фото с телефона могут быть повёрнуты);
- Composer 2 или заранее загруженный каталог `vendor/`;
- MySQL 8 (рекомендуется) или SQLite;
- права на запись в `storage/` и вложенные каталоги (`storage/cache/`, `storage/logs/`, `storage/trash/`,
  `storage/backups/`, `storage/media-meta/`), `public/images/posts/`, `public/uploads/editor/`,
  `public/uploads/thumbs/` и корень проекта (для создания `.env`); подкаталоги кэша создаются автоматически;
- HTTPS для веб-режима (исключение — `localhost`).

Проверить окружение можно на первом шаге мастера: все пункты должны быть зелёными.

## Подготовка ключа

Веб-установщик не создаёт ключ сам. Создайте файл `storage/install.key` по SSH или в терминале хостинга:

```bash
php bin/install-key.php
```

Команда выведет случайный ключ и сохранит его в `storage/install.key` с правами `600`. Скопируйте ключ — он
понадобится на первом шаге. Повторная генерация: `php bin/install-key.php --force`.

## Веб-режим

1. Настройте домен и HTTPS в панели хостинга.
2. Загрузите проект и выполните `composer install --no-dev --optimize-autoloader` (или загрузите `vendor/`).
3. Откройте `https://example.com/install`.
4. **Окружение** — проверьте расширения и права, вставьте ключ.
5. **База данных** — укажите MySQL (хост, порт, имя, пользователь, пароль) или путь к SQLite. Установщик проверит
   подключение и откажется работать, если в базе уже есть таблицы приложения.
6. **Сайт и администратор** — название, автор, описание, URL, email и пароль. Пароль проверяется политикой:
   12+ символов, буква и цифра, без частей email и имени.
7. **Установка** — проверьте параметры и нажмите «Установить». Можно включить демо-контент.
8. **Готово** — удалите каталог `install/` с сервера.

Что делает установщик:

- сохраняет существующий `.env` как `.env.backup-ГГГГММДД-ЧЧММСС`;
- записывает новый `.env` с `APP_DEBUG=false`, `APP_URL`, `SESSION_SECURE=auto`, `TRUST_PROXY=0`;
- включает `HSTS_MAX_AGE=31536000`, если `APP_URL` начинается с `https://`;
- создаёт таблицы через `App\Core\Schema` (MySQL и SQLite);
- создаёт администратора с `password_hash()`;
- опционально создаёт 3 категории, 3 тега и одну опубликованную статью (контент проходит `ContentSanitizer`);
- пишет `storage/installed.lock`, чтобы мастер нельзя было запустить повторно;
- удаляет `storage/install.key`.

### Защита веб-режима

- доступ только по HTTPS, кроме `localhost`/`127.0.0.1`;
- отдельная сессия `mvc_install` с CSRF-токеном;
- ключ из `storage/install.key` сравнивается через `hash_equals()`;
- `install/.htaccess` запрещает прямой доступ к файлам каталога;
- после установки `/install` показывает страницу «Сайт уже установлен», а не мастер;
- CSP установщика запрещает скрипты, стили только inline.

## CLI-режим

```bash
php bin/install-key.php
php install/install.php
```

Мастер последовательно спросит тип БД, параметры подключения, данные сайта и администратора. Пароль вводится
без эха (если доступен `stty`). Перед изменениями показывается сводка и запрос подтверждения `yes`.

CLI-режим также требует `storage/install.key` и отказывается работать при наличии `storage/installed.lock`.
Это защищает от случайного повторного запуска на боевом сервере.

## Настройка Beget

1. В панели Beget включите PHP 8.3 и нужные расширения (`pdo_mysql`, `dom`, `gd`, `fileinfo`, `mbstring`, `zip`,
   `exif`).
2. Создайте базу MySQL и пользователя, запишите имя базы, логин и пароль.
3. Загрузите проект в каталог сайта. Предпочтительный вариант — направить docroot на `public/`.
   Если домен жёстко привязан к `public_html` и сменить корень нельзя, используйте схему с проектом рядом
   с `public_html` и симлинками из раздела ниже. Если проект загружен в корень домена, сработает корневой
   `.htaccess` (при установке укажите `ASSETS_BASE=/public`).
4. Включите бесплатный SSL Let's Encrypt и проверьте `https://`.
5. Выполните `composer install --no-dev --optimize-autoloader` по SSH или загрузите `vendor/` локально.
6. Создайте ключ и откройте `/install` (или запустите `php install/install.php`).
7. После установки удалите `install/`, проверьте `chmod 600 .env` и права на каталоги.

### Фиксированный `public_html`: установка через симлинки

Если домен настроен на `/home/USER/domain/public_html` и сменить корень в панели Beget нельзя, не загружайте
код приложения в `public_html`. Положите проект целиком в соседний каталог, а в `public_html` оставьте только
точку входа и статику:

```text
/home/USER/domain/
├── mvc-2026/          # проект: src, vendor, storage, install, public…
└── public_html/       # корень домена
    ├── .htaccess      # копия public/.htaccess
    ├── index.php      # симлинк на mvc-2026/public/index.php
    ├── assets         # симлинк на mvc-2026/public/assets
    ├── images         # симлинк на mvc-2026/public/images
    └── uploads        # симлинк на mvc-2026/public/uploads
```

1. Разместите проект рядом с `public_html` и установите зависимости:

```bash
cd /home/USER/domain
git clone git@github.com:madhowl/madhowl_ru.git mvc-2026
cd mvc-2026
composer install --no-dev --optimize-autoloader
```

Если проект уже загружен другим способом, достаточно, чтобы каталог `mvc-2026` находился вне `public_html`.

2. Подготовьте `public_html`: удалите стандартную заглушку хостинга (`index.html`, если она есть), но не
   трогайте `.well-known` — он нужен для Let's Encrypt. Если в `public_html` уже есть каталоги `assets`,
   `images` или `uploads`, переименуйте их в резервные копии. Сохраните старый `.htaccess`:

```bash
APP=/home/USER/domain/mvc-2026
PUBLIC_HTML=/home/USER/domain/public_html

cp "$PUBLIC_HTML/.htaccess" "$PUBLIC_HTML/.htaccess.bak" 2>/dev/null || true
```

3. Создайте симлинки и скопируйте `.htaccess`:

```bash
ln -sfnT "$APP/public/index.php" "$PUBLIC_HTML/index.php"
ln -sfnT "$APP/public/assets" "$PUBLIC_HTML/assets"
ln -sfnT "$APP/public/images" "$PUBLIC_HTML/images"
ln -sfnT "$APP/public/uploads" "$PUBLIC_HTML/uploads"
cp "$APP/public/.htaccess" "$PUBLIC_HTML/.htaccess"
```

`router.php` переносить не нужно — он предназначен только для локального `php -S`. Файл `.htaccess` лучше
копировать, а не симлинковать, чтобы Apache не зависел от чтения симлинка.

4. Проверьте настройки:

- в `.env` значение `ASSETS_BASE=` должно быть пустым (в мастере поле «Префикс статики» оставьте пустым):
  сайт отдаётся из корня домена, а не из `/public`;
- каталоги `storage/cache/`, `storage/logs/`, `public/images/posts/`, `public/uploads/editor/`,
  `public/uploads/thumbs/` должны быть доступны на запись;
- Apache на Beget должен следовать симлинкам (`FollowSymLinks`); обычно это включено.

5. Установите сайт из каталога проекта:

```bash
cd "$APP"
php bin/install-key.php
php install/install.php
```

Вместо CLI можно открыть `https://ваш-домен/install`: запрос через `public_html/index.php` попадёт в
`public/index.php`, который перехватит установщик.

После установки удалите установщик и ограничьте права на `.env`:

```bash
rm -rf "$APP/install"
chmod 600 "$APP/.env"
```

6. Проверьте:

- `https://ваш-домен/` открывается;
- `https://ваш-домен/assets/css/style.css` отдаётся;
- `https://ваш-домен/vendor/autoload.php`, `https://ваш-домен/.env` и `https://ваш-домен/storage/logs/`
  возвращают 404;
- `/login` и `/admin` работают;
- cron-задачи указывают на реальный путь проекта, например:
  `php /home/USER/domain/mvc-2026/bin/backup.php --quiet`.

Если хостинг не следует симлинкам или создание ссылок недоступно, используйте запасной вариант: загрузите
проект целиком в `public_html` и при установке укажите `ASSETS_BASE=/public`. В корне проекта сработает
корневой `.htaccess`, который закрывает служебные каталоги (`src`, `config`, `storage`, `vendor`, `.env`)
от прямого доступа.

Если docroot указывает на корень проекта, в поле «Префикс статики» укажите `/public`. При docroot = `public/`
или установке через симлинки из `public_html` оставьте поле пустым.

## После установки

```bash
rm -rf install
chmod 600 .env
```

Проверьте:

- `https://example.com/` открывается без ошибок;
- `https://example.com/login` пускает созданного администратора;
- `https://example.com/admin` доступен только после входа;
- `curl -I https://example.com/` содержит CSP и HSTS;
- каталоги `storage/`, `storage/cache/`, `storage/cache/twig/`, `storage/cache/task-status/`,
  `storage/cache/throttle/`, `storage/cache/system-checks/`, `storage/logs/`, `storage/media-meta/`,
  `storage/trash/`, `storage/backups/`, `public/images/posts/`, `public/uploads/editor/`,
  `public/uploads/thumbs/` доступны на запись (служебные подкаталоги создаются автоматически);
- ошибки приложения пишутся в `storage/logs/app-YYYY-MM-DD.log` и видны в блоке «Журнал ошибок» на `/admin/system`,
  а `LOG_RETENTION_DAYS` (по умолчанию 14) задаёт срок их хранения;
- `APP_DEBUG=false`, `APP_URL` с `https://`;
- добавьте в cron очистку корзины медиатеки, например раз в сутки:
  `php /путь/к/сайту/bin/cleanup-media-trash.php`;
- добавьте в cron очистку старого журнала действий (по умолчанию хранит 90 дней, порог задаётся `--days=N`):
  `php /путь/к/сайту/bin/cleanup-admin-actions.php --days=90`;
- настройте cron резервного копирования (архивы и восстановление — в [backup.md](backup.md)), например раз в
  сутки: `php /путь/к/сайту/bin/backup.php --quiet`. После запуска скрипты пишут маркеры в
  `storage/cache/task-status/`, а их статусы видны на `/admin/system`;
- добавьте в cron системную проверку для истории и динамики дашборда (например, раз в час):
  `php /путь/к/сайту/bin/system-check.php --quiet`. Снимки пишутся в
  `storage/cache/system-checks/history.jsonl`; пороги уведомлений наблюдаемости задаются в `/admin/settings` или
  секции `observability` файла `config/site.php`.

Полный чек-лист безопасности — в [security.md](security.md).

## Демо-контент

Установщик создаёт:

- категории **PHP**, **Архитектура**, **Инструменты**;
- теги **PHP**, **Безопасность**, **MySQL**;
- статью **«Добро пожаловать в блог»** со статусом «опубликована».

Статья не использует обложку: на карточках показывается `public/images/default-cover.jpg`. Всё можно изменить или
удалить в админке.

## Если что-то пошло не так

| Симптом | Что проверить |
|---|---|
| `storage/install.key не найден` | Выполните `php bin/install-key.php`; файл должен быть в `storage/`, не в `public/` |
| `Неверный ключ установки` | Скопируйте содержимое файла целиком, без лишних пробелов |
| `Требуется HTTPS` | Включите SSL; для локальной проверки используйте `localhost` |
| `Не удалось подключиться к базе` | Хост, порт, имя базы, логин/пароль; для Beget хост обычно `localhost` |
| `В базе уже есть таблицы` | Укажите пустую базу или удалите таблицы вручную; установщик не делает `DROP` |
| `Каталог недоступен для записи` | Выставьте права `775` на `storage/` и каталоги загрузок |
| Ошибка 500 после установки | Проверьте `storage/logs/`, `APP_DEBUG`, наличие `vendor/autoload.php` |
| Не загружаются стили | Проверьте `ASSETS_BASE` (`/public` при docroot = корень проекта) |

Для переустановки на тестовом окружении удалите `storage/installed.lock`, очистите базу и создайте новый ключ.
На боевом сайте сначала сделайте резервную копию.
