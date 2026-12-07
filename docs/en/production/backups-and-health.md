---
title: "Backups and health checks"
description: "Take a consistent SQLite backup and prove that you can recover a session from it."
---

A backup is only useful if a saved session can be recovered from it. Reuse the consumer Compose setup from [Deploying the HTTP API](deploying-the-api.md), including a known session ID and its saved position. We will restore a copy into an isolated Compose project.

## What to keep together

- The **database** snapshot.
- The **graph catalogue** that those sessions use.
- The exact API/web image references (and digests where recorded), configuration and graph versions. If you build from source, keep the corresponding commit and lock file too.

The token can be recovered from your secret manager or replaced.

## Take the snapshot

Do not copy `sessions.sqlite` while the API is running. SQLite runs in WAL mode, so recent writes may live in a separate `-wal` file and a plain copy can silently miss them. Use SQLite's backup operation. Download [sqlite-backup.php](https://docs.execkernel.org/examples/production/sqlite-backup.php) beside your Compose file. It takes two absolute paths and refuses to overwrite the destination. PHP and SQLite are already available in the API container:

```sh
test ! -e snapshot.sqlite
umask 077
docker compose exec -T api php /dev/stdin \
  /var/lib/execkernel/sessions.sqlite /var/lib/execkernel/snapshot.sqlite \
  < sqlite-backup.php

docker compose cp api:/var/lib/execkernel/snapshot.sqlite ./snapshot.sqlite
chmod 600 snapshot.sqlite
docker compose exec -T api rm /var/lib/execkernel/snapshot.sqlite
```

On success it prints `integrity_check`, the number of sessions and migrations, and a SHA-256. Then move the copy off that machine, and keep it private: it contains your users' context and history.

If you use a non-container deployment, you can run the same script with PHP and the SQLite3 extension:

```sh
php sqlite-backup.php "$PWD/var/sessions.sqlite" "$PWD/var/snapshot.sqlite"
```

## Restore somewhere else

Use an isolated copy of the project directory with its matching graphs, token configuration, image pair and snapshot, and a distinct Compose project and port. The example uses a fresh project named `restore-check`. Choose a free port, and never run these commands against your live project. Copy the database into the empty volume before the API starts:

```sh
EXECKERNEL_PORT=4322 docker compose -p restore-check run --rm --no-deps -T --entrypoint sh api -eu -c '
  test -z "$(ls -A /var/lib/execkernel)"
  umask 077
  cat > /var/lib/execkernel/sessions.sqlite
' < snapshot.sqlite

EXECKERNEL_PORT=4322 docker compose -p restore-check up -d --no-build --wait
```

The `test` line stops you from mixing a restored database with old WAL files. The consumer Compose uses a named volume scoped to the project. Make sure your deployment has not overridden it with a shared external volume or a live database bind mount. The graph directory must be the matching copy, not a changing live catalogue.

## Prove it

1. `curl --fail http://127.0.0.1:4322/healthz` answers `"status":"ok"`.
2. Send the authenticated resume request from the [HTTP API quick start](../getting-started/http-api-quickstart.md) to port 4322, with the original session ID and the restored service token. Compare the node, context and history with the saved observation.
3. If something looks wrong, run `PRAGMA integrity_check` on the database.

Then stop only the restore-check project with `docker compose -p restore-check down`. If you no longer need its isolated test volume, add `-v` deliberately. Never delete the live volume.

## What health checks tell you

`/healthz` verifies that the API can open the database, that its schema matches the migrations and that the graph catalogue can be validated. It does **not** check data integrity, that a given session exists or that a new write will succeed. The `api` container's own check only tests that PHP-FPM is listening.

## When recovery fails

| You see | Look at |
| --- | --- |
| API does not start, or `/healthz` returns `503` | Token file, permissions, migrations, graph files; read the logs |
| `Session not found.` | The id, whether it existed at snapshot time, and expiry |
| The session cannot load its graph | The catalogue you restored |
| An older position than expected | Writes after the snapshot are not in it |

Restoring does not reset session clocks: a session older than the TTL expires even if the backup is fine.
