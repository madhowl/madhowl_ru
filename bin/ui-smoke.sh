#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

if [ ! -d node_modules/playwright ]; then
    echo "Playwright не установлен. Выполните: PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 npm install" >&2
    exit 1
fi

port="${UI_PORT:-8766}"
base_url="http://127.0.0.1:${port}"
tmp_dir="$(mktemp -d /tmp/mvc-ui-smoke.XXXXXX)"
db_path="${tmp_dir}/smoke.sqlite"
server_log="${tmp_dir}/server.log"
server_pid=""

cleanup() {
    if [ -n "$server_pid" ] && kill -0 "$server_pid" 2>/dev/null; then
        kill "$server_pid" 2>/dev/null || true
        wait "$server_pid" 2>/dev/null || true
    fi
    rm -rf "$tmp_dir"
}
trap cleanup EXIT

php bin/db-init.php --driver=sqlite --database="$db_path" --fresh \
    --seed=sql/seed_blog_data_deepseek.sql >/dev/null
php bin/create-user.php --driver=sqlite --database="$db_path" \
    --email="${ADMIN_EMAIL:-admin@example.com}" \
    --password="${ADMIN_PASSWORD:-Vj7#mQ2pLx9a}" >/dev/null
php bin/create-user.php --driver=sqlite --database="$db_path" \
    --email="${EDITOR_EMAIL:-editor@example.com}" \
    --password="${EDITOR_PASSWORD:-Vj7#mQ2pLx9a}" \
    --name="Редактор" --role=editor >/dev/null
php -r '
$pdo = new PDO("sqlite:" . $argv[1]);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$adminId = (int) $pdo->query("SELECT id FROM users WHERE email = \"admin@example.com\"")->fetchColumn();
$stmt = $pdo->prepare(
    "INSERT INTO admin_actions (user_id, user_name, user_email, action, entity_type, entity_id, label, ip_address, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
);
$now = time();
for ($i = 1; $i <= 31; $i++) {
    $at = date("Y-m-d H:i:s", $now - $i * 60);
    $stmt->execute([$adminId, "Администратор", "admin@example.com", "article.update", "article", $i, "Статья-" . $i, "127.0.0.1", $at, $at]);
}
for ($i = 1; $i <= 4; $i++) {
    $at = date("Y-m-d H:i:s", $now - (100 + $i) * 60);
    $stmt->execute([$adminId, "Администратор", "admin@example.com", "user.create", "user", $i, "Пользователь-" . $i, "127.0.0.1", $at, $at]);
}
' "$db_path" >/dev/null

php_bin="${PHP_BIN:-$(php -r 'echo PHP_BINARY;')}"
env DB_CONNECTION=sqlite DB_DATABASE="$db_path" \
    "$php_bin" -S "127.0.0.1:${port}" -t public public/router.php >"$server_log" 2>&1 &
server_pid=$!

ready=0
for _ in $(seq 1 50); do
    if curl -fsS "${base_url}/login" >/dev/null 2>&1; then
        ready=1
        break
    fi
    sleep 0.1
done

if [ "$ready" -ne 1 ]; then
    echo "Не удалось запустить сервер на ${base_url}" >&2
    tail -n 30 "$server_log" >&2
    exit 1
fi

set +e
BASE_URL="$base_url" \
    ADMIN_EMAIL="${ADMIN_EMAIL:-admin@example.com}" \
    ADMIN_PASSWORD="${ADMIN_PASSWORD:-Vj7#mQ2pLx9a}" \
    EDITOR_EMAIL="${EDITOR_EMAIL:-editor@example.com}" \
    EDITOR_PASSWORD="${EDITOR_PASSWORD:-Vj7#mQ2pLx9a}" \
    node tools/ui-smoke.mjs
status=$?
set -e

if [ "$status" -ne 0 ]; then
    tail -n 30 "$server_log" >&2
fi

exit "$status"
