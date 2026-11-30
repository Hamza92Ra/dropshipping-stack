#!/usr/bin/env bash
set -euo pipefail
umask 077

mode=${1:?mode}
value=${2:-}
revision=${3:-}
host=hdropshipping.com
args=(--noproxy '*' --silent --connect-timeout 3 --max-time 10)
case "$mode" in
    trial)
        [[ "$value" =~ ^[0-9]+$ ]]
        base="http://127.0.0.1:$value"
        args+=(-H "Host: $host" -H 'X-Forwarded-Proto: https')
        ;;
    origin)
        args+=(--unix-socket "$value")
        base="https://$host"
        ;;
    edge)
        base="https://$host"
        ;;
    *) exit 2 ;;
esac
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT

request() {
    local status expected=$1 path=$2
    shift 2
    status=$(curl "${args[@]}" -D "$tmp/headers" -o "$tmp/body" -w '%{http_code}' "$@" "$base$path") || return 1
    if [[ "$status" != "$expected" ]]; then
        printf 'HTTP probe failed (%s expected, %s received)\n' "$expected" "$status" >&2
        return 1
    fi
}

probe=$(date +%s%N)
request 200 "/?release_check=$probe"
grep -qi 'DropshippingStack' "$tmp/body"
request 200 "/api/search.php?q=shopify&release_check=$probe"
jq -e 'type == "array" and any(.[]; .slug == "shopify")' "$tmp/body" >/dev/null
request 200 "/tool/shopify?release_check=$probe"
grep -qi 'Shopify' "$tmp/body"
request 200 "/assets/css/style.css?release_check=$probe"
grep -qi '^Content-Type: text/css' "$tmp/headers"
request 401 '/api/chat-api.php' -H 'Content-Type: application/json' --data '{"message":"Shopify"}'
request 403 '/config.php'
if [[ -n "$revision" ]]; then
    request 200 "/assets/release.txt?revision=$revision&probe=$probe"
    [[ "$(<"$tmp/body")" == "$revision" ]]
    grep -qi '^Cache-Control:.*no-store' "$tmp/headers"
fi

if [[ "$mode" != trial ]]; then
    redirect=$(curl "${args[@]}" -o /dev/null -w '%{http_code} %{redirect_url}' "https://www.$host/")
    [[ "$redirect" == "301 https://$host/" ]]
    for path in register.php resend-verification.php forgot-password.php reset-password.php; do
        request 503 "/$path"
        grep -qi '^Cache-Control:.*no-store' "$tmp/headers"
        request 503 "/$path" --data ''
        grep -qi '^Cache-Control:.*no-store' "$tmp/headers"
    done
fi
