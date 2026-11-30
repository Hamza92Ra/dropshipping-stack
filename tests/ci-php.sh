#!/usr/bin/env bash
set -euo pipefail
umask 077
tmp=$(mktemp -d)
db="dstack-php-$(openssl rand -hex 5)"
# shellcheck disable=SC2329 # Called by the EXIT trap.
cleanup() {
    docker rm -fv "$db" >/dev/null 2>&1 || true
    rm -rf -- "$tmp"
}
trap cleanup EXIT

# MariaDB runs with its own UID. The outer temporary directory restricts host access.
install -d -m 0777 "$tmp/socket"
docker run -d --name "$db" --network none --log-driver none \
    --env MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 \
    --mount "type=bind,src=$tmp/socket,dst=/probe" \
    mariadb:11.4 --socket=/probe/db.sock --skip-networking --event-scheduler=OFF >/dev/null

for ((i=0; i<60; i++)); do
    if docker exec "$db" sh -c 'test "$(cat /proc/1/comm)" = mariadbd' >/dev/null 2>&1 &&
        mariadb-admin --no-defaults --socket="$tmp/socket/db.sock" -u root ping >/dev/null 2>&1; then
        TEST_DB_SOCKET="$tmp/socket/db.sock" TEST_SCHEMA_SQL="$PWD/tests/fixtures/schema.sql" python3 tests/integration.py
        exit
    fi
    sleep 1
done
echo 'Disposable MariaDB 11.4 did not start.'
exit 1
