#!/usr/bin/env bash
set -uo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

log="$(mktemp "${TMPDIR:-/tmp}/mvc-check.XXXXXX.log")"

if composer check >"$log" 2>&1; then
    tests="$(grep -Eo 'OK \([0-9]+ tests?, [0-9]+ assertions?\)' "$log" | tail -n 1 || true)"
    stan="$(grep -F '[OK] No errors' "$log" | tail -n 1 | sed 's/^[[:space:]]*//; s/[[:space:]]*$//' || true)"
    twig="$(grep -E '^Twig lint OK' "$log" | tail -n 1 || true)"
    frontend="$(grep -E '^(Checked [0-9]+ files in|Frontend check:)' "$log" | tail -n 1 || true)"
    rm -f "$log"
    printf 'check OK: %s; %s; %s; %s; %s\n' "${twig:-Twig OK}" "${frontend:-frontend OK}" "${tests:-tests passed}" "${stan:-PHPStan OK}"
    exit 0
fi

status=$?
tail -n 80 "$log" >&2
printf '\ncheck FAILED (exit %d). Full log: %s\n' "$status" "$log" >&2
exit "$status"
