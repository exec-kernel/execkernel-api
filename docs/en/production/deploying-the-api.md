---
title: "Deploying the HTTP API"
description: "Run the API with Docker Compose, configure access and understand what each layer rejects."
---

The [HTTP API quick start](https://docs.execkernel.org/getting-started/http-api-quickstart/) starts a service from published images. Here we reuse that deployment to configure access, retain data and understand which layer handles a request.

## What gets deployed

| Piece | Job | Must survive an update |
| --- | --- | --- |
| `web` (Nginx) | Receives HTTP, applies rate and size limits | Its configuration |
| `api` (PHP-FPM) | Runs the engine | Its image |
| `sessions` volume | SQLite database | **Yes, and back it up** |
| Graph catalogue | JSON graphs the API may serve | The graphs used by live sessions |
| Token file | The single credential | Kept in your secret manager |

Only Nginx publishes a port, on `127.0.0.1:4320` by default. It speaks plain HTTP: for remote access put it behind your TLS proxy or a private network.

## Prepare your deployment

Use the [consumer Compose file](https://docs.execkernel.org/examples/getting-started/compose.yaml) and token setup from the quick start. Docker and Docker Compose are enough to run the service; there is no need to build the images or install PHP on the host.

Keep the published image pair together:

- `execkernel/api:{{API_VERSION}}`
- `execkernel/web:{{API_VERSION}}`

Once the graph directory and token file are prepared, run:

```bash
docker compose pull
docker compose up -d --no-build --wait
curl --fail http://127.0.0.1:4320/healthz
```

The token file must be readable by the non-root container user, with access to its host directory restricted. At startup the API checks the token, catalogue and database, and applies migrations. If it does not start, inspect `docker compose logs --tail 50 api web`.

## Check that a session survives a restart

A green health check does not prove your data persists. Start a session with a catalogue graph, make a choice, note the `session_id`, then:

```sh
docker compose down
docker compose up -d --no-build --wait
```

Call `/execkernel/session/resume` with that id: you should get the same node you were on.

## Configure

| Setting | Default | Notes |
| --- | --- | --- |
| `EXECKERNEL_API_TOKEN_FILE` | `./.secrets/api-token` | 32 to 256 characters: letters, digits, `_`, `-` |
| `EXECKERNEL_SESSION_TTL_SECONDS` | `86400` | Positive integer |
| `EXECKERNEL_BIND`, `EXECKERNEL_PORT` | `127.0.0.1`, `4320` | Host side of the port |
| `EXECKERNEL_API_IMAGE`, `EXECKERNEL_WEB_IMAGE` | API and web tags shown above | Select the compatible published pair |
| `EXECKERNEL_DEMO_UI` | `0` | Set to `1` only if you intend to expose the demo UI |

Inside the container the database is `/var/lib/execkernel/sessions.sqlite` and graphs are read from `/app/resources/graphs`. Compose fixes both, so exporting the variables on the host does not move them.

The consumer Compose mounts your trusted `./graphs/` directory read-only. Add or replace files there only after reviewing their definitions. The host directory must exist and its contents must be readable by the API user.

Every `*.json` in that directory is loaded and needs a unique `graph_code` and `graph_id`. One invalid file can stop the API from starting, so try changes on a separate instance first. The catalogue exposes one active definition per code; do not put two revisions with the same code in this directory. Keep the definitions that live sessions depend on; see [versioning](https://docs.execkernel.org/guides/versioning/).

The runtime also accepts optional `EXECKERNEL_CUSTOM_RULE_MAX_MS`, `EXECKERNEL_RULE_MAX_MS`, `EXECKERNEL_NAVIGATION_MAX_MS` and `EXECKERNEL_OPERATION_MAX_MS`. Empty values leave the respective threshold disabled. See [Limits and circuit breakers](https://docs.execkernel.org/guides/limits/) for what those budgets measure.

## Access

`/healthz` is public. Everything under `/execkernel/` requires `Authorization: Bearer <token>`; otherwise the answer is `401` with `EK-API-003`. The built-in browser demo is disabled by default; enabling it exposes only its static UI routes. It does not change the protected API, seed the mounted catalogue, or remove persistence. Use the appropriate demo definitions if you want to explore it.

That token identifies **your backend**, not a user. A session id is not a credential either. Your backend must decide who may use each session before calling the API, and the token must never reach a browser. There is only one token at a time; to rotate it, update the file and your client, then recreate the containers:

```sh
docker compose up -d --no-build --force-recreate --wait
```

## Limits

| Rejected by | Response | Rule |
| --- | --- | --- |
| Nginx | `429 EK-RATE-429`, `Ingress rate limit exceeded.` | 10 requests per second per connecting IP, bursts of 40 |
| Nginx | `413 EK-INPUT-400` | Body larger than 128 KiB |
| API | `401 EK-API-003` | Token |
| API | `400` | Invalid JSON, duplicate keys, context that is not a flat object of scalar values |

Behind another proxy, all users may share the proxy's IP and therefore one bucket. Responses carry no `Retry-After`. After a `429` slow down, and when you do not know whether a write happened, `resume` before trying again.

The HTTP rate limit belongs to Nginx (or your own ingress), not to the embedded Slim application. It is separate from the engine's session transition policy. The supplied Docker deployment does not expose `/internal/metrics`. For a custom host, metrics registration is opt-in and requires its own access policy; see [Metrics and analytics](https://docs.execkernel.org/production/metrics-and-analytics/).

## Build from source (optional)

If you are developing the API or customizing the images, use the [API source repository](https://github.com/exec-kernel/execkernel-api) and the compatible Core checkout identified by its Composer dependency pin. Its `deploy/build-local.sh` builds the two images from that source. This is a separate workflow, not a requirement for using the published images.

For local testing from the API checkout with PHP and dependencies installed, `deploy/preflight.php` prepares the database and checks configuration; `deploy/runtime.php` is the protected runtime entrypoint. PHP's development server is not a substitute for Nginx in production. The separate demo bootstrap is opt-in.

## Updating

Back up first ([backups and health](backups-and-health.md)), select the new compatible image tags and try them against an isolated restored copy before changing the live project. Update the image pair together and recreate the containers. Keep the old image references and matching graph catalogue with the backup. Startup may migrate the database, so going back to the old image alone is not a safe rollback.

`docker compose down` keeps the sessions volume. `docker compose down -v` **deletes it**.
