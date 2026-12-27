#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

port="${DEV_PORT:-8000}"
db_path="${DEV_DB:-/tmp/mvc-2026-dev.sqlite}"
seed="${DEV_SEED:-sql/seed_blog_data_deepseek.sql}"
email="${ADMIN_EMAIL:-admin@example.com}"
password="${ADMIN_PASSWORD:-Vj7#mQ2pLx9a}"
reset=0

usage() {
    cat <<'EOF'
Использование: bash bin/dev-server.sh [опции]

Поднимает локальный PHP-сервер на временной SQLite-БД.

Опции:
  --port=N          Порт сервера (по умолчанию 8000 или DEV_PORT)
  --database=PATH   Путь к SQLite-файлу (по умолчанию /tmp/mvc-2026-dev.sqlite)
  --seed=PATH       SQL-файл сида (по умолчанию sql/seed_blog_data_deepseek.sql)
  --no-seed         Не импортировать сид при создании БД
  --reset           Пересоздать БД заново
  --help            Показать эту справку
EOF
}

while (($# > 0)); do
    case "$1" in
        --port=*)
            port="${1#*=}"
            ;;
        --port)
            shift || true
            port="${1:-}"
            ;;
        --database=*)
            db_path="${1#*=}"
            ;;
        --database)
            shift || true
            db_path="${1:-}"
            ;;
        --seed=*)
            seed="${1#*=}"
            ;;
        --seed)
            shift || true
            seed="${1:-}"
            ;;
        --no-seed)
            seed=""
            ;;
        --reset)
            reset=1
            ;;
        --help|-h)
            usage
            exit 0
            ;;
        *)
            echo "Неизвестная опция: $1" >&2
            usage >&2
            exit 1
            ;;
    esac
    shift || true
done

if ! [[ "$port" =~ ^[0-9]+$ ]] || ((port < 1 || port > 65535)); then
    echo "Некорректный порт: $port" >&2
    exit 1
fi

if [ -z "$db_path" ]; then
    echo "Укажите путь к SQLite-файлу" >&2
    exit 1
fi

case "$db_path" in
    /*) ;;
    *) db_path="$(pwd)/${db_path}" ;;
esac

if [ -n "$seed" ] && [ ! -f "$seed" ] && [ ! -f "$root/${seed}" ]; then
    echo "Файл сида не найден: $seed" >&2
    exit 1
fi

php_bin="${PHP_BIN:-$(php -r 'echo PHP_BINARY;')}"
initialized=0

if [ "$reset" -eq 1 ] || [ ! -f "$db_path" ]; then
    args=(bin/db-init.php --driver=sqlite --database="$db_path" --fresh)
    if [ -n "$seed" ]; then
        args+=(--seed="$seed")
    fi

    "$php_bin" "${args[@]}"
    "$php_bin" bin/create-user.php --driver=sqlite --database="$db_path" \
        --email="$email" --password="$password"
    initialized=1
fi

echo "Dev server: http://127.0.0.1:${port}"
echo "Database: ${db_path}"
if [ "$initialized" -eq 1 ]; then
    echo "Admin: ${email} / ${password}"
else
    echo "Admin: ${email} (существующая БД; --reset для пересоздания)"
fi

exec env DB_CONNECTION=sqlite DB_DATABASE="$db_path" \
    "$php_bin" -S "127.0.0.1:${port}" -t public public/router.php
