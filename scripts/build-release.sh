#!/usr/bin/env bash
# Builds release/cheapdeals.zip for upload to Hostinger shared hosting
# (vendor included, so the server needs neither SSH nor Composer).
# Run from the project root on your computer or in CI: bash scripts/build-release.sh
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="$ROOT/release"
rm -rf "$OUT" && mkdir -p "$OUT/cheapdeals"

git -C "$ROOT" archive HEAD | tar -x -C "$OUT/cheapdeals"
cd "$OUT/cheapdeals"
composer install --prefer-dist --no-dev --optimize-autoloader --no-interaction --no-progress
rm -rf tests scripts .github node_modules
find vendor -type d -name .git -prune -exec rm -rf {} +
cd "$OUT" && zip -qr cheapdeals.zip cheapdeals
echo "Created $OUT/cheapdeals.zip"
