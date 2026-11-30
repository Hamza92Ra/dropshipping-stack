# Oracle release runbook

## Production baseline

The Oracle website is the Compose service `website` in project `dropshipping-stack`. MariaDB is service `db`, with named volume `dropshipping-stack_mariadb_data` and application database `ds_final_20261129204135`. The active Compose path comes from `/opt/dropshipping-stack-active-release`. Its server-only environment file is `/home/hamza/dropshipping-stack/.env`. The Cloudflare connector uses the Nginx TLS listener at `/run/dropshipping-tunnel/origin.sock`. Nginx forwards to the website at `127.0.0.1:8081`.

The release helper compares the resolved website environment with the running container in memory, checks the live database container and volume, and preserves the Compose configuration and all environment settings other than `WEBSITE_IMAGE`. Nginx, the Tunnel, SSL certificates, DNS, and the existing account-route restrictions remain in place. The archived r4 deployment context provided the application baseline. The PHP base image uses its existing digest. The MariaDB fixture contains table definitions and synthetic records.

## One-time setup after approval

1. Require pull requests and the **test-and-build** check on GitHub `main`. Require review of workflow and deployment changes. This branch replaces the historical push-triggered AwardSpace FTP workflow. Confirm the Oracle workflow is the only automated release workflow after merge.
2. In **Settings → Environments → Production**, restrict deployment branches to `main`, configure required reviewers, enable **Prevent self-review**, and disable administrator bypass. Use one person to dispatch and another to approve. Run a release dispatch through the approval step before installing the Oracle helper to verify the job waits for review. The transfer command independently checks the review history and requires an approval by someone other than the dispatcher. The Oracle helper checks the same history at transfer and activation using the public GitHub API. [GitHub environment setup](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments)
3. Use the existing authorized Oracle SSH connection from the operator workstation. Pin the server host key using the already verified fingerprint and retain source-IP restrictions. The workstation needs Bash, authenticated `gh` with Actions read access, `jq`, `sha256sum`, and OpenSSH. GitHub needs no Oracle SSH key, database password, registry credential, or other production secret.
4. From a reviewed checkout on the Oracle host, install the four files below as root. The host needs Docker with the Compose plugin, systemd, Bash, curl, jq, Python 3, OpenSSL, GNU coreutils/util-linux, and outbound HTTPS to `api.github.com`. Installation copies files only. Review the exact paths and the selected environment file mode against the saved production configuration before installation. Use the server's existing administrative access and leave the SSH rules unchanged.

   ```bash
   sudo install -d -m 0755 /usr/local/libexec
   sudo install -o root -g root -m 0755 deploy/oracle-release /usr/local/sbin/dropshipping-deploy
   sudo install -o root -g root -m 0644 deploy/release-auth.sh /usr/local/libexec/dropshipping-release-auth.sh
   sudo install -o root -g root -m 0755 deploy/smoke.sh /usr/local/libexec/dropshipping-smoke
   sudo install -o root -g root -m 0644 tests/fixtures/catalog.sql /usr/local/libexec/dropshipping-catalog.sql
   ```

   The operator needs permission to run the installed helper with `sudo -n`. For the existing `hamza` SSH user, the following helper-only rule can be installed after approval using `sudo visudo -f /etc/sudoers.d/dropshipping-deploy`.

   ```sudoers
   hamza ALL=(root) NOPASSWD: /usr/local/sbin/dropshipping-deploy
   ```

   Check it with `sudo visudo -c` and test it with `sudo -n -l /usr/local/sbin/dropshipping-deploy`. Keep unrestricted root and Docker access separate from release operation. Update the four installed files together after reviewing changes.

## Routine updates

1. Start from reviewed `main` and work in a feature branch. Local integration tests use Docker, PHP CLI with MySQL, mbstring and curl extensions, the MariaDB client, Python 3 and OpenSSL.

   ```bash
   git switch main
   git pull --ff-only origin main
   git switch -c feature/short-description
   tests/ci-php.sh
   ```

2. Commit the changes and open a PR. CI runs PHP lint, isolated PHP integration tests against MariaDB 11.4, a Linux amd64 Docker build, and HTTP smoke checks against the built image. CI runs again on merges to `main`. The image tag and OCI revision use the full Git commit SHA. CI builds from a clean Git archive, and the Docker context limits which files enter the image.
3. Dispatch from the reviewed `main` commit using the GitHub CLI. The list command reports the run ID and commit SHA.

   ```bash
   gh workflow run deploy.yml --ref main --repo Hamza92Ra/dropshipping-stack
   gh run list --workflow deploy.yml --event workflow_dispatch --branch main --limit 5 \
       --repo Hamza92Ra/dropshipping-stack --json databaseId,headSha,status,conclusion,url
   gh run watch RUN_ID --repo Hamza92Ra/dropshipping-stack --exit-status
   ```

   Review the build and release changes. A different authorized reviewer uses **Review deployments → Production → Approve and deploy** in the run UI. Both jobs must finish successfully. Start a new dispatch for retries. Release artifacts expire after 14 days. Same-repository PRs publish a `ci-preview-<SHA>` artifact for three days. Its PR event and artifact name make it ineligible for Oracle deployment. [Reviewing deployments](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/review-deployments)
4. With the production approver's sign-off, use a trusted local copy of the transfer script and the pinned Oracle SSH alias. Plan for a brief interruption during the single website container replacement.

   ```bash
   deploy/approved-release.sh RUN_ID FULL_COMMIT_SHA ORACLE_SSH_ALIAS
   ```

   The script verifies the dispatch, independent approval, current main SHA, and GitHub artifact digest. It sends the original GitHub artifact ZIP through the existing SSH connection. Oracle independently checks the run, approval, current commit and GitHub ZIP digest, then checks the image ID, tag, architecture and revision. The helper acquires the production lock and saves a checksummed configuration receipt under `/var/lib/dropshipping-deploy/backups/`. It tags the running image for rollback and tests the new container on a dynamic loopback port with a disposable schema cloned from the current schema definitions. Trial records are synthetic, the trial user is limited to its own schema, and outbound mail is disabled. The helper then changes the website image selection and recreates only `website` with pulls and builds disabled.
5. Read the completion status and record the receipt with the GitHub run ID. Checks cover Docker health, the unchanged MariaDB container and volume, private Unix-socket HTTPS, public HTTPS, the Git revision served through both paths, catalog/search, static assets, the canonical redirect and the account-route restrictions.

   ```bash
   sudo journalctl -u dropshipping-app-deploy -n 30 --no-pager
   ```

   Keep the current and previous verified release images and corresponding receipts. Exclude rollback images from image cleanup. The protected receipt contains the original application environment. Keep receipts on trusted storage and run only the status commands above in shared terminals.

## Application rollback

If activation fails, the helper restores the prior environment and recreates `website` with the saved image. It repeats the private and public health checks. The systemd transaction continues if the SSH client disconnects. The host lock covers transfers, activation, recovery, and rollback. The pending receipt persists if a process or host failure interrupts activation.

After an interrupted activation, inspect the journal and run recovery on Oracle. For a deliberate rollback of the current release, use its receipt. The helper checks that the receipt matches the current image and application settings.

```bash
sudo /usr/local/sbin/dropshipping-deploy recover
sudo /usr/local/sbin/dropshipping-deploy rollback release-YYYYMMDDTHHMMSSZ-XXXXXXXXXX
```

If recovery cannot verify restoration, keep the receipt and pending marker and investigate from Oracle. The receipt contains the exact preceding image ID, retained tag, Compose snapshot and environment snapshot. Validate it with `sha256sum --check --strict SHA256SUMS` from its directory. Remove any interrupted trial container, its same-named DB user and schema only after matching the exact `ds_trial_…` name to the interrupted run. A repeat release waits for the pending activation to be resolved.

## Separate database migration procedure

The image workflow applies zero migrations. The November 10 SQL files record the existing production schema changes and initialize disposable CI fixtures. Every future migration needs a separate approved change window and a DBA operator. Use additive changes first so the current and candidate images both work throughout the rollout.

1. Review the exact SQL and its checksum, expected lock and runtime, preconditions, row and relationship checks, and the strategy for writes made after migration. Record acceptance criteria and the application image to deploy. Rehearse the steps with a recent protected database backup on an isolated MariaDB 11.4 instance. Disable its event scheduler and outbound integrations. Test the existing image against the restored and migrated schemas, and test the candidate image against the migrated schema with a disposable DML-only database user. Include authentication and affected writes.
2. During the approved production window, use a root shell on Oracle with tracing off. Hold the same exclusive lock until the backup, migration, verification, and decision have completed. Put application writes and any background writers in the approved maintenance state. Use the existing local Docker access on Oracle. The MariaDB password stays inside its container.

   ```bash
   set +x
   set -euo pipefail
   umask 077
   install -d -m 0700 /var/lib/dropshipping-deploy
   exec 9>/var/lib/dropshipping-deploy/production.lock
   flock -n 9
   test ! -e /var/lib/dropshipping-deploy/pending
   database=ds_final_20261129204135
   release=$(cat /opt/dropshipping-stack-active-release)
   db_id=$(docker compose -p dropshipping-stack -f "$release/app/compose.yaml" \
       --env-file /home/hamza/dropshipping-stack/.env ps -q db)
   test -n "$db_id"
   test "$(docker inspect -f '{{.State.Health.Status}}' "$db_id")" = healthy
   backup=$(mktemp -d /var/lib/dropshipping-deploy/migration.XXXXXXXX)
   timeout --kill-after=5s 120s docker exec "$db_id" sh -ec '
       export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"
       exec mariadb-dump -u root --lock-all-tables --quick --hex-blob --routines --events --triggers "$1"
   ' sh "$database" | gzip -1 > "$backup/database.sql.gz"
   gzip -t "$backup/database.sql.gz"
   gzip -dc "$backup/database.sql.gz" | awk '
       /^-- Dump completed/ { complete=1 }
       /^USE |^CREATE DATABASE / { unsafe=1 }
       END { exit (!complete || unsafe) }
   '
   (cd "$backup" && sha256sum database.sql.gz > SHA256SUMS && sha256sum --check --strict SHA256SUMS)
   ```

3. Before applying SQL, verify the exact new backup by restoring it into a new schema on an isolated instance with the event scheduler off. Use a protected transfer and verify `SHA256SUMS` and `gzip -t` at the destination. Run the restore and check using an authorized client config file kept outside Git.

   ```bash
   mariadb --defaults-extra-file=/secure/rehearsal-client.cnf -e 'CREATE DATABASE dstack_restore_check CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
   gzip -dc database.sql.gz | mariadb --defaults-extra-file=/secure/rehearsal-client.cnf dstack_restore_check
   mariadb-check --defaults-extra-file=/secure/rehearsal-client.cnf --check --quick --databases dstack_restore_check
   ```

   Compare expected table counts, checked relationships, and integrity results with the frozen source. Rehearse the reviewed migration on the restored schema and repeat the compatibility checks for both images. Retain the backup securely.
4. With writes still held and the host lock held, apply the verified SQL once using the current database explicitly. Run the migration-specific SQL checks, `mariadb-check`, and the current image's health and affected-path checks before reopening traffic. Protect the SQL and results from shared terminal output.

   ```bash
   migration=/secure/reviewed-migration.sql
   sha256sum --check --strict /secure/reviewed-migration.sha256
   docker exec -i "$db_id" sh -ec '
       export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"
       exec mariadb -u root "$1"
   ' sh "$database" < "$migration" > /dev/null 2>&1

   docker exec "$db_id" sh -ec '
       export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"
       exec mariadb-check -u root --check --quick --databases "$1"
   ' sh "$database" > /dev/null 2>&1
   ```

5. On failure, keep the write hold. Many DDL statements commit independently, so verify schema and data before deciding whether to continue or recover. Restore into a new schema, preserve the original and any new writes, and verify the restore before an independently approved change to the database pointer. Application rollback leaves all committed database changes in place and relies on backward-compatible migrations. Release the lock once the migration is complete, then start the separately approved application release if needed.
