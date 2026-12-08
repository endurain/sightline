#!/bin/sh
# Runs every Vantage test against a running dev site, then deletes the test traffic.
# Config: env vars, see tests/README.md. Exit status is non-zero if anything failed.
cd "$(dirname "$0")" || exit 2
PHPBIN="${VT_PHP:-php}"
phpx() { if [ -n "$VT_DB_SOCKET" ]; then "$PHPBIN" -d error_reporting=E_ERROR -d mysqli.default_socket="$VT_DB_SOCKET" "$@"; else "$PHPBIN" -d error_reporting=E_ERROR "$@"; fi; }

status=0
for t in php/*-test.php; do
  echo "== $t"; phpx "$t" || status=1
done
for t in unit/*.js browser/*.js mcp/*.js; do
  [ "$t" = browser/lib.js ] && continue
  echo "== $t"; node "$t" || status=1
done
echo "== cleanup"; phpx php/cleanup-selftest.php
exit $status
