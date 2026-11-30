#!/usr/bin/env bash
set -euo pipefail
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
mkdir "$tmp/bin"
export TEST_APPROVAL_DIR="$tmp"
export TEST_APPROVAL_SHA=0123456789abcdef0123456789abcdef01234567
export PATH="$tmp/bin:$PATH"

python3 - "$tmp/release.zip" <<'PY'
import sys
import zipfile
with zipfile.ZipFile(sys.argv[1], "w") as archive:
    archive.writestr("image.id", "sha256:" + "a" * 64 + "\n")
    archive.writestr("image.tar.gz", "test payload")
PY
cat > "$tmp/bin/gh" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
sha=$TEST_APPROVAL_SHA
case "${*: -1}" in
    */actions/runs/123)
        event=workflow_dispatch
        if [[ "$TEST_APPROVAL_CASE" == pr ]]; then event=pull_request; fi
        printf '{"event":"%s","path":".github/workflows/deploy.yml","conclusion":"success","run_attempt":1,"head_branch":"main","head_sha":"%s","head_repository":{"full_name":"Hamza92Ra/dropshipping-stack"},"actor":{"login":"dispatcher"}}\n' "$event" "$sha"
        ;;
    */actions/runs/123/approvals)
        case "$TEST_APPROVAL_CASE" in
            missing) echo '[]'; exit ;;
            self) reviewer=Dispatcher ;;
            *) reviewer=independent ;;
        esac
        status=approved
        if [[ "$TEST_APPROVAL_CASE" == rejected ]]; then status=rejected; fi
        printf '[{"state":"%s","environments":[{"name":"Production"}],"user":{"login":"%s"}}]\n' "$status" "$reviewer"
        ;;
    */git/ref/heads/main)
        if [[ "$TEST_APPROVAL_CASE" == stale ]]; then sha=${sha//0/1}; fi
        printf '{"object":{"sha":"%s"}}\n' "$sha"
        ;;
    */actions/runs/123/artifacts)
        digest=$(sha256sum "$TEST_APPROVAL_DIR/release.zip")
        printf '{"artifacts":[{"name":"dropshipping-stack-%s","expired":false,"id":7,"digest":"sha256:%s"}]}\n' "$sha" "${digest%% *}"
        ;;
    */actions/artifacts/7/zip)
        cat "$TEST_APPROVAL_DIR/release.zip"
        if [[ "$TEST_APPROVAL_CASE" == tampered ]]; then printf 'changed'; fi
        ;;
    *) exit 2 ;;
esac
MOCK
cat > "$tmp/bin/ssh" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
case "${*: -1}" in
    *' receive '*)
        cmp -s "$TEST_APPROVAL_DIR/release.zip" -
        echo receive >> "$TEST_APPROVAL_DIR/ssh"
        ;;
    *' start '*) echo start >> "$TEST_APPROVAL_DIR/ssh" ;;
    *) exit 2 ;;
esac
MOCK
chmod +x "$tmp/bin/"*
for mode in pr missing self rejected stale tampered; do
    if TEST_APPROVAL_CASE=$mode deploy/approved-release.sh 123 "$TEST_APPROVAL_SHA" local-fixture >/dev/null 2>&1; then
        printf 'Release gate accepted %s.\n' "$mode" >&2
        exit 1
    fi
    [[ ! -e "$tmp/ssh" ]]
done
TEST_APPROVAL_CASE=approved deploy/approved-release.sh 123 "$TEST_APPROVAL_SHA" local-fixture
[[ "$(<"$tmp/ssh")" == $'receive\nstart' ]]
echo 'Approval gate passed independent approval, stale commit, and artifact integrity checks.'

# Check ZIP extraction with the runtime available on Oracle.
(
    source deploy/release-auth.sh
    mkdir "$tmp/package"
    release_unpack "$tmp/release.zip" "$tmp/package"
    [[ "$(<"$tmp/package/image.tar.gz")" == "test payload" ]]
)

# Exercise the host entry points without a Docker daemon or a network connection.
for mode in pr missing self rejected; do
    for request in receive deploy; do
        if (
            source deploy/oracle-release
            source deploy/release-auth.sh
            exec 3>&1
            state="$TEST_APPROVAL_DIR"
            mkdir -p "$state/inbox" "$state/backups"
            export TEST_APPROVAL_CASE=$mode
            # shellcheck disable=SC2329 # Called by release_authorize.
            release_api() { gh api "$1"; }
            "$request" 123 "$TEST_APPROVAL_SHA"
        ) </dev/null >/dev/null 2>&1; then
            printf 'Oracle %s accepted %s.\n' "$request" "$mode" >&2
            exit 1
        fi
    done
done
echo 'Oracle receive and activation rejected PR, missing, self and rejected approvals.'
