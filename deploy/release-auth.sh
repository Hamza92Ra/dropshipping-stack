#!/usr/bin/env bash
# Shared GitHub release checks for the operator and Oracle.
release_repo=Hamza92Ra/dropshipping-stack

release_main_head() {
    [[ "$(release_api git/ref/heads/main | jq -er '.object.sha')" == "$1" ]] ||
        { fail 'The approved commit is no longer the head of main.'; return 1; }
}

release_authorize() {
    local run=$1 sha=$2 metadata actor
    metadata=$(release_api "actions/runs/$run") || return 1
    actor=$(jq -er --arg sha "$sha" --arg repo "$release_repo" '
        select(.event == "workflow_dispatch" and .path == ".github/workflows/deploy.yml" and
            .conclusion == "success" and .run_attempt == 1 and .head_branch == "main" and
            .head_sha == $sha and .head_repository.full_name == $repo)
        | .actor.login | select(type == "string" and length > 0)
    ' <<<"$metadata") || { fail 'Run must be a successful first-attempt release dispatch from this main commit.'; return 1; }
    release_api "actions/runs/$run/approvals" | jq -e --arg actor "$actor" '
        [.[] | select(any(.environments[]; (.name | ascii_downcase) == "production"))] as $reviews
        | any($reviews[]; .state == "approved" and (.user.login | type == "string") and
            (.user.login | ascii_downcase) != ($actor | ascii_downcase))
          and all($reviews[]; .state != "rejected")
    ' >/dev/null || { fail 'An independent production environment approval is required.'; return 1; }
    release_main_head "$sha"
}

release_artifact() {
    local run=$1 name=$2
    release_api "actions/runs/$run/artifacts" | jq -er --arg name "$name" '
        [.artifacts[] | select(.name == $name and .expired == false)]
        | if length == 1 then .[0] else error("Expected exactly one available artifact") end
        | select((.id | tostring | test("^[0-9]+$")) and (.digest | test("^sha256:[0-9a-f]{64}$")))
        | [.id, (.digest | sub("^sha256:"; ""))] | @tsv
    '
}

release_unpack() {
    python3 - "$1" "$2" <<'PYZIP'
import re
import shutil
import sys
import zipfile
from pathlib import Path

directory = Path(sys.argv[2])
with zipfile.ZipFile(sys.argv[1]) as artifact:
    if sorted(artifact.namelist()) != ["image.id", "image.tar.gz"]:
        sys.exit(1)
    if artifact.getinfo("image.id").file_size != 72:
        sys.exit(1)
    image_id = artifact.read("image.id")
    if not re.fullmatch(rb"sha256:[0-9a-f]{64}\n", image_id):
        sys.exit(1)
    if not 0 < artifact.getinfo("image.tar.gz").file_size <= 400 * 1024**2:
        sys.exit(1)
    with artifact.open("image.tar.gz") as archive, (directory / "image.tar.gz").open("wb") as output:
        shutil.copyfileobj(archive, output)
    (directory / "image.id").write_bytes(image_id)
PYZIP
}

release_checksum() {
    local file=$1 expected=$2 actual
    [[ -f "$file" && ! -L "$file" ]] || return 1
    actual=$(sha256sum "$file") || return 1
    [[ "${actual%% *}" == "$expected" ]]
}
