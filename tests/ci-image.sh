#!/usr/bin/env bash
set -euo pipefail
umask 077
image=${1:?image}
revision=${2:?revision}
# Match the verified Oracle MariaDB minor series.
db_image=mariadb:11.4
tag="dstack-ci-$(openssl rand -hex 5)"
db="$tag-db"
web="$tag-web"
tmp=$(mktemp -d)
# shellcheck disable=SC2329 # Called by the EXIT trap.
cleanup() {
    docker rm -fv "$web" "$db" >/dev/null 2>&1 || true
    docker network rm "$tag" >/dev/null 2>&1 || true
    rm -rf -- "$tmp"
}
trap cleanup EXIT

docker network create "$tag" >/dev/null
printf 'MARIADB_ROOT_PASSWORD=%s\nMARIADB_DATABASE=fixture\n' "$(openssl rand -hex 24)" > "$tmp/db.env"
password=$(openssl rand -hex 24)
docker run -d --name "$db" --network "$tag" --network-alias db \
    --env-file "$tmp/db.env" "$db_image" --skip-log-bin --event-scheduler=OFF >/dev/null

for ((i=0; i<60; i++)); do
    if docker exec "$db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; then break; fi
    sleep 1
done
docker exec "$db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 || { echo 'Fixture database did not start.'; exit 1; }

{
    cat tests/fixtures/schema.sql database/migrations/2026-11-10-verification-expiry.sql \
        database/migrations/2026-11-10-newsletter.sql tests/fixtures/catalog.sql
    printf "CREATE USER 'fixture'@'%%' IDENTIFIED BY '%s'; GRANT SELECT, INSERT, UPDATE, DELETE ON fixture.* TO 'fixture'@'%%';\n" "$password"
} | docker exec -i "$db" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -u root fixture' >/dev/null 2>&1 || { echo 'Fixture database initialization failed.'; exit 1; }

printf 'DB_HOST=db\nDB_NAME=fixture\nDB_USER=fixture\nDB_PASSWORD=%s\nAPP_HTTPS_ONLY=1\nAPP_DISABLE_OUTBOUND_EMAIL=1\n' "$password" > "$tmp/web.env"
docker run -d --name "$web" --network "$tag" --env-file "$tmp/web.env" --log-driver none \
    -p 127.0.0.1::80 "$image" >/dev/null
port=$(docker port "$web" 80/tcp)
port=${port##*:}
for ((i=0; i<20; i++)); do
    if deploy/smoke.sh trial "$port" "$revision" >"$tmp/smoke" 2>&1; then
        echo 'Built image passed private Apache and database smoke checks.'
        exit 0
    fi
    sleep 1
done
cat "$tmp/smoke"
exit 1
