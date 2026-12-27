#!/usr/bin/env bash
set -euo pipefail

root="$(git rev-parse --show-toplevel 2>/dev/null || (cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd))"
cd "$root"

if (($# > 0)); then
    files=("$@")
else
    mapfile -t files < <(find public/assets/js public/assets/css -type f \( -name '*.js' -o -name '*.css' \) | sort)
fi

existing=()
for file in "${files[@]}"; do
    if [ -f "$file" ]; then
        existing+=("$file")
    fi
done

if ((${#existing[@]} == 0)); then
    echo "Frontend check: no JS/CSS files"
    exit 0
fi

if [ -x node_modules/.bin/biome ]; then
    node_modules/.bin/biome check "${existing[@]}"
    exit 0
fi

if command -v node >/dev/null 2>&1; then
    js_files=()
    for file in "${existing[@]}"; do
        if [[ "$file" == *.js ]]; then
            js_files+=("$file")
        fi
    done

    for file in "${js_files[@]}"; do
        node --check "$file"
    done

    echo "Frontend check: Biome не установлен, выполнена только проверка синтаксиса JS (npm install)" >&2
    exit 0
fi

echo "Frontend check: пропущено, не найдены node и Biome (npm install)" >&2
