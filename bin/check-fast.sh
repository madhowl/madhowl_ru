#!/usr/bin/env bash
set -euo pipefail

root="$(git rev-parse --show-toplevel 2>/dev/null || (cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd))"
cd "$root"

if (($# > 0)); then
    files=("$@")
else
    mapfile -t files < <(git diff --cached --name-only --diff-filter=ACMR -- '*.php')
fi

existing=()
for file in "${files[@]}"; do
    if [ -f "$file" ]; then
        existing+=("$file")
    fi
done

if ((${#existing[@]} == 0)); then
    echo "Fast check: no PHP files"
    exit 0
fi

echo "Fast check: ${#existing[@]} PHP file(s)"

for file in "${existing[@]}"; do
    php -l "$file" >/dev/null
done
echo "PHP syntax: OK"

vendor/bin/php-cs-fixer fix --dry-run --diff --path-mode=intersection --config=.php-cs-fixer.dist.php "${existing[@]}"

src_files=()
for file in "${existing[@]}"; do
    if [[ "$file" == src/* ]]; then
        src_files+=("$file")
    fi
done

if ((${#src_files[@]} > 0)); then
    vendor/bin/phpstan analyse --no-progress --memory-limit=512M "${src_files[@]}"
else
    echo "PHPStan: no changed src/ files"
fi
