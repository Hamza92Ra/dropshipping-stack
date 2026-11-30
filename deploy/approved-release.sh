#!/usr/bin/env bash
set +x
set -euo pipefail
umask 077
unset GH_DEBUG

run=${1:-}
sha=${2:-}
host=${3:-}
if [[ $# != 3 || ! "$run" =~ ^[0-9]+$ || ! "$sha" =~ ^[0-9a-f]{40}$ || ! "$host" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]]; then
    echo 'Usage: deploy/approved-release.sh RUN_ID FULL_COMMIT_SHA ORACLE_SSH_ALIAS' >&2
    exit 2
fi
fail() { printf '%s\n' "$*" >&2; exit 1; }
# shellcheck source=deploy/release-auth.sh
source "${BASH_SOURCE[0]%/*}/release-auth.sh"
release_api() { gh api --hostname github.com "repos/$release_repo/$1"; }

release_authorize "$run" "$sha"
artifact=$(release_artifact "$run" "dropshipping-stack-$sha") || fail 'The approved artifact is unavailable.'
read -r artifact_id zip_digest <<<"$artifact"
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
release_api "actions/artifacts/$artifact_id/zip" > "$tmp/release.zip"
release_checksum "$tmp/release.zip" "$zip_digest" || fail 'GitHub artifact digest mismatch.'

ssh_oracle() {
    ssh -T -o BatchMode=yes -o StrictHostKeyChecking=yes -o ForwardAgent=no -o ClearAllForwardings=yes "$host" "$@"
}
ssh_oracle "sudo -n /usr/local/sbin/dropshipping-deploy receive $run $sha" < "$tmp/release.zip"
release_main_head "$sha"
ssh_oracle "sudo -n /usr/local/sbin/dropshipping-deploy start $run $sha" </dev/null
