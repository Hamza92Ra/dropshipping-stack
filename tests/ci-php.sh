#!/usr/bin/env bash
set -euo pipefail
umask 077
tmp=$(mktemp -d)
db_pid=''
# shellcheck disable=SC2329 # Called by the EXIT trap.
cleanup() {
    if [[ -n "$db_pid" ]]; then
        kill "$db_pid" 2>/dev/null || true
        wait "$db_pid" 2>/dev/null || true
    fi
    rm -rf -- "$tmp"
}
trap cleanup EXIT
mariadb-install-db --no-defaults --datadir="$tmp/data" --auth-root-authentication-method=normal --skip-test-db \
    >"$tmp/install.log" 2>&1 || { echo 'Disposable MariaDB setup failed.'; exit 1; }
mariadbd --no-defaults --datadir="$tmp/data" --skip-networking --socket="$tmp/db.sock" \
    --pid-file="$tmp/db.pid" --log-error="$tmp/db.log" --event-scheduler=OFF &
db_pid=$!
for ((i=0; i<30; i++)); do
    if mariadb-admin --no-defaults --socket="$tmp/db.sock" -u root ping >/dev/null 2>&1; then
        TEST_DB_SOCKET="$tmp/db.sock" TEST_SCHEMA_SQL="$PWD/tests/fixtures/schema.sql" python3 tests/integration.py
        exit
    fi
    sleep 1
done
echo 'Disposable MariaDB did not start.'
exit 1
