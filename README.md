<img src="https://execkernel.org/favicon.svg" alt="ExecKernel logo" width="64" height="64">

# ExecKernel API

**An HTTP service for the [ExecKernel](https://github.com/exec-kernel/execkernel) graph-based workflow engine.**

[Website](https://execkernel.org/) · [Documentation](https://docs.execkernel.org/) · [Interactive showcase](https://showcase.execkernel.org/) · [Español](README.es.md)

Run ExecKernel as a separate service when your application is not written in PHP, or when several applications share the same graph definitions and execution rules.

The API loads your graphs, evaluates transitions and persists sessions in SQLite. Your application supplies context and requests a transition; the service returns the resulting state and content for the current step.

```mermaid
flowchart LR
    Client["Your backend"] -->|HTTP + Bearer token| Web["Nginx"]
    Web --> API["PHP-FPM / ExecKernel"]
    Graphs["Graph catalogue"] --> API
    API --> DB[("SQLite sessions")]
```

## Quick start with Docker

Requirements: Docker with Compose, a shell, curl and OpenSSL. No PHP, Composer, repository checkout or image build is required.

Create a new project directory and download the consumer Compose file and example graph from the documentation:

```bash
mkdir execkernel-tutorial
cd execkernel-tutorial
mkdir graphs
chmod 755 graphs
curl -fsSLo compose.yaml https://docs.execkernel.org/examples/getting-started/compose.yaml
curl -fsSLo graphs/delivery-options.json https://docs.execkernel.org/examples/getting-started/delivery-options.json
chmod 644 graphs/delivery-options.json

mkdir -p .secrets
chmod 700 .secrets
(umask 077; test -e .secrets/api-token || openssl rand -hex 32 > .secrets/api-token)
chmod 444 .secrets/api-token
```

The Compose file selects the versioned [API](https://hub.docker.com/r/execkernel/api) and [web](https://hub.docker.com/r/execkernel/web) images, mounts the catalogue read-only and stores sessions in a named volume. The token must be readable by the non-root container user; the private host directory restricts access. Keep it out of Git and browser code.

Start the service and check that it is ready:

```bash
docker compose pull
docker compose up -d --no-build --wait

export EXECKERNEL_BASE_URL=http://127.0.0.1:4320
export EXECKERNEL_API_TOKEN="$(cat .secrets/api-token)"
curl -fsS "$EXECKERNEL_BASE_URL/healthz"
```

The health response contains `"status":"ok"`. Only the web container publishes a port, bound to loopback by default. Change `EXECKERNEL_PORT` and the base URL together if port 4320 is occupied.

## Drive a session

The example graph describes collection and home delivery. Start an execution with delivery unavailable:

```bash
curl -fsS "$EXECKERNEL_BASE_URL/execkernel/session/start" \
  -H "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"flow":"delivery-options","lang":"en","context":{"delivery_available":false}}'
```

The response contains the `session_id`, execution state and a payload with the current title and choices. Collection (edge 10) is available; home delivery (edge 20) is blocked.

Copy the returned session identifier, then select collection:

```bash
SESSION_ID=paste-the-session-id-here
curl -fsS "$EXECKERNEL_BASE_URL/execkernel/session/next" \
  -H "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d "{\"session_id\":\"$SESSION_ID\",\"edge_id\":10}"
```

The session reaches terminal node 2, and the payload contains the collection message. The engine rejects edge 20 from the initial step with HTTP 403 and code `EK-SEC-NAV-002` while delivery is unavailable.

Resume the stored session later (the default lifetime is 24 hours):

```bash
curl -fsS "$EXECKERNEL_BASE_URL/execkernel/session/resume" \
  -H "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d "{\"session_id\":\"$SESSION_ID\"}"
```

To stop the service, run `docker compose down`. The SQLite volume is retained; `down -v` deletes it.

See the [complete HTTP quick start](https://docs.execkernel.org/getting-started/http-api-quickstart/) for the graph, response details and troubleshooting.

## Integrate with your application

| I want to... | Start here |
| --- | --- |
| Call the service from PHP | [Remote PHP quick start](https://docs.execkernel.org/getting-started/remote-php-quickstart/) |
| Call it from JavaScript or TypeScript | [JavaScript and TypeScript quick start](https://docs.execkernel.org/getting-started/javascript-typescript-quickstart/) |
| Use HTTP directly | [Endpoint reference](https://docs.execkernel.org/reference/http-api-endpoints/) |
| Run a production deployment | [Deploying the API](https://docs.execkernel.org/production/deploying-the-api/) |
| Preserve data and configure access | [Backups and health](https://docs.execkernel.org/production/backups-and-health/) · [Security](https://docs.execkernel.org/production/security/) |

The PHP client is included in [execkernel/execkernel](https://packagist.org/packages/execkernel/execkernel). The JavaScript and TypeScript client is available as [@execkernel/sdk](https://www.npmjs.com/package/@execkernel/sdk).

The HTTP API supports graph inspection, session creation, transitions, status, resume and deletion. HTTP context is a flat object with string keys and scalar values (strings, booleans and finite numbers).

## Deployment boundaries

- The supplied deployment is a single API instance with persistent SQLite sessions, Nginx ingress and PHP-FPM.
- The deployment token authenticates your backend, not your users. Your application must enforce user authorization, supply trusted context and perform business operations.
- Keep the token server-side. Use a trusted private network or TLS ingress for remote access.
- The browser demo is disabled by default. Set `EXECKERNEL_DEMO_UI=1` only if you intend to expose its static interface and have mounted the appropriate demo graphs. It uses the protected, persistent runtime. See the [deployment guide](https://docs.execkernel.org/production/deploying-the-api/).

## Build from source (optional)

This path is for developing or customizing the API, not for running the published images.

With Git, Docker/Compose, Bash, Python 3 and OpenSSL, place compatible checkouts of the API and [Core](https://github.com/exec-kernel/execkernel) in sibling directories. From the API checkout:

```bash
export EXECKERNEL_API_IMAGE=execkernel-api:local
export EXECKERNEL_WEB_IMAGE=execkernel-web:local
export EXECKERNEL_PORT=14320

mkdir -p .secrets
chmod 700 .secrets
(umask 077; test -e .secrets/api-token || openssl rand -hex 32 > .secrets/api-token)
chmod 444 .secrets/api-token
# Empty placeholder for this local build's Compose configuration.
(umask 077; test -e .secrets/composer-auth.json || printf '{}\n' > .secrets/composer-auth.json)

bash deploy/build-local.sh ../execkernel
docker compose -p execkernel-source-example up -d --no-build --wait
python3 examples/http-quickstart.py
# Terminal node: 2
docker compose -p execkernel-source-example down
```

The build script requires the exact Core commit pinned by the API's Composer lock. The [bundled HTTP example](examples/http-quickstart.py) uses the [demo graph](resources/graphs/demo.json) included in the repository deployment, not the delivery graph above. The separate `public/index.php` in-memory demo requires `EXECKERNEL_DEMO_BOOTSTRAP=1` and is not the Docker runtime.

## Status and license

Version: v0.3.0. ExecKernel is in public development (0.x); minor releases may introduce deliberate breaking changes. PHP 8.2/8.3, HTTP integration and isolated deployment checks run in CI.

[Changelog](CHANGELOG.md) · [MIT License](LICENSE) · [Third-party notices](THIRD_PARTY_NOTICES.md) · [Issues](https://github.com/exec-kernel/execkernel-api/issues)
