#!/usr/bin/env bash
set +x
set -euo pipefail
umask 077
unset GH_DEBUG

repo=Hamza92Ra/dropshipping-stack
run=${1:-}
sha=${2:-}
host=${3:-}
if [[ $# != 3 || ! "$run" =~ ^[0-9]+$ || ! "$sha" =~ ^[0-9a-f]{40}$ || ! "$host" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]]; then
    echo 'Usage: deploy/approved-release.sh RUN_ID FULL_COMMIT_SHA ORACLE_SSH_ALIAS' >&2
    exit 2
fi
fail() { printf '%s\n' "$*" >&2; exit 1; }
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
api() { gh api --hostname github.com "repos/$repo/$1"; }

api "actions/runs/$run" > "$tmp/run.json"
jq -e --arg sha "$sha" --arg repo "$repo" '
    .event == "workflow_dispatch" and .path == ".github/workflows/deploy.yml" and
    .conclusion == "success" and .run_attempt == 1 and .head_branch == "main" and
    .head_sha == $sha and .head_repository.full_name == $repo
' "$tmp/run.json" >/dev/null || fail 'Run must be a successful first-attempt release dispatch from this main commit.'
actor=$(jq -er '.actor.login' "$tmp/run.json")
api "actions/runs/$run/approvals" | jq -e --arg actor "$actor" '
    [.[] | select(any(.environments[]; .name == "production"))] as $reviews
    | any($reviews[]; .state == "approved" and (.user.login | type == "string") and .user.login != $actor)
      and all($reviews[]; .state != "rejected")
' >/dev/null || fail 'An independent production environment approval is required.'

check_head() {
    [[ "$(api git/ref/heads/main | jq -er '.object.sha')" == "$sha" ]] || fail 'The approved commit is no longer the head of main.'
}
check_head

artifact=$(api "actions/runs/$run/artifacts" | jq -cer --arg name "dropshipping-stack-$sha" '
    [.artifacts[] | select(.name == $name and .expired == false)]
    | if length == 1 then .[0] else error("Expected exactly one available artifact") end
')
artifact_id=$(jq -er '.id | tostring | select(test("^[0-9]+$"))' <<<"$artifact")
zip_digest=$(jq -er '.digest | select(test("^sha256:[0-9a-f]{64}$"))' <<<"$artifact")
api "actions/artifacts/$artifact_id/zip" > "$tmp/release.zip"
actual=$(sha256sum "$tmp/release.zip")
[[ "${actual%% *}" == "${zip_digest#sha256:}" ]] || fail 'GitHub artifact digest mismatch.'
unzip -p "$tmp/release.zip" image.id > "$tmp/image.id"
unzip -p "$tmp/release.zip" image.tar.gz > "$tmp/image.tar.gz"
image_id=$(<"$tmp/image.id")
[[ "$image_id" =~ ^sha256:[0-9a-f]{64}$ ]] || fail 'Invalid image ID in the release package.'
archive_digest=$(sha256sum "$tmp/image.tar.gz")
archive_digest=${archive_digest%% *}

ssh_oracle() {
    ssh -T -o BatchMode=yes -o StrictHostKeyChecking=yes -o ForwardAgent=no -o ClearAllForwardings=yes "$host" "$@"
}
ssh_oracle "sudo -n /usr/local/sbin/dropshipping-deploy receive $sha $archive_digest ${image_id#sha256:}" < "$tmp/image.tar.gz"
check_head
ssh_oracle "sudo -n /usr/local/sbin/dropshipping-deploy start $sha $archive_digest ${image_id#sha256:}" </dev/null
