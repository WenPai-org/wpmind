#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

cmd="${1:-verify-all}"

run_lint() {
  if [ -x vendor/bin/parallel-lint ] || command -v composer >/dev/null 2>&1; then
    composer lint
  else
    find . \( -path ./vendor -o -path ./node_modules -o -path ./.git \) -prune -o -name "*.php" -print0 | xargs -0 -n1 php -l >/dev/null
  fi
  if [ -f lib/wenpai-admin-ui/VENDOR_MANIFEST.sha256 ]; then
    (cd lib/wenpai-admin-ui && grep -v '^#' VENDOR_MANIFEST.sha256 | sha256sum -c - >/dev/null)
  fi
  echo "LINT PASS"
}

run_test() {
  composer test
  composer analyze
  composer cs
}

run_package() {
  python3 scripts/build-candidate.py --check 2>/dev/null || python3 scripts/build-candidate.py
}

case "$cmd" in
  lint) run_lint ;;
  test) run_test ;;
  package) run_package ;;
  verify-all) run_lint && run_test ;;
  *) echo "Usage: $0 {lint|test|package|verify-all}" >&2; exit 2 ;;
esac
