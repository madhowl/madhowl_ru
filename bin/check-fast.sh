#!/usr/bin/env bash
set -euo pipefail

root="$(git rev-parse --show-toplevel 2>/dev/null || (cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd))"
cd "$root"

php_candidates=()
frontend_candidates=()

if (($# > 0)); then
    for file in "$@"; do
        case "$file" in
            *.php) php_candidates+=("$file") ;;
            *.js|*.css) frontend_candidates+=("$file") ;;
        esac
    done
else
    mapfile -t php_candidates < <(git diff --cached --name-only --diff-filter=ACMR -- '*.php')
    mapfile -t frontend_candidates < <(git diff --cached --name-only --diff-filter=ACMR -- 'public/assets/js/*.js' 'public/assets/css/*.css')
fi

php_files=()
for file in "${php_candidates[@]}"; do
    if [ -f "$file" ]; then
        php_files+=("$file")
    fi
done

frontend_files=()
for file in "${frontend_candidates[@]}"; do
    if [ -f "$file" ]; then
        frontend_files+=("$file")
    fi
done

if ((${#php_files[@]} == 0 && ${#frontend_files[@]} == 0)); then
    echo "Fast check: no changed files"
    exit 0
fi

if ((${#php_files[@]} > 0)); then
    echo "Fast check: ${#php_files[@]} PHP file(s)"

    for file in "${php_files[@]}"; do
        php -l "$file" >/dev/null
    done
    echo "PHP syntax: OK"

    vendor/bin/php-cs-fixer fix --dry-run --diff --path-mode=intersection --config=.php-cs-fixer.dist.php "${php_files[@]}"

    src_files=()
    for file in "${php_files[@]}"; do
        if [[ "$file" == src/* ]]; then
            src_files+=("$file")
        fi
    done

    if ((${#src_files[@]} > 0)); then
        vendor/bin/phpstan analyse --no-progress --memory-limit=512M "${src_files[@]}"
    else
        echo "PHPStan: no changed src/ files"
    fi
fi

if ((${#frontend_files[@]} > 0)); then
    echo "Fast check: ${#frontend_files[@]} JS/CSS file(s)"
    bash bin/check-frontend.sh "${frontend_files[@]}"
fi
