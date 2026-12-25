#!/usr/bin/env bash
# Lint all runtime and test PHP/JS sources and run focused PHPCS checks.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

status=0

while IFS= read -r -d '' file; do
    if ! php -l "$file" >/dev/null; then
        php -l "$file" || true
        status=1
    fi
done < <(find . -path ./vendor -prune -o -path ./build -prune -o -path ./.git -prune -o -name '*.php' -print0)

if command -v node >/dev/null 2>&1; then
    while IFS= read -r -d '' file; do
        if ! node --check "$file"; then
            echo "JavaScript syntax check failed: $file" >&2
            status=1
        fi
    done < <(find assets tests -type f -name '*.js' -print0 2>/dev/null)
else
    echo "node not found; skipped JavaScript syntax check." >&2
fi

PHPCS="${PHPCS_BIN:-$ROOT/vendor/bin/phpcs}"
if [ ! -x "$PHPCS" ] && command -v phpcs >/dev/null 2>&1; then
    PHPCS="$(command -v phpcs)"
fi
if [ ! -x "$PHPCS" ]; then
    echo "Run 'composer install' or set PHPCS_BIN before linting (phpcs is missing)." >&2
    exit 1
fi

php -d memory_limit=1G "$PHPCS" --standard="$ROOT/phpcs.xml.dist"

if [ "$status" -ne 0 ]; then
    exit 1
fi

echo "Lint and focused PHPCS checks passed."
