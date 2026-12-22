#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

git config core.hooksPath .githooks
chmod +x .githooks/pre-commit bin/check-fast.sh bin/check-quiet.sh

echo "Git hooks enabled: core.hooksPath=.githooks"
