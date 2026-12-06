# ExecKernel API

[Español](README.es.md)

**An optional HTTP service for [ExecKernel](https://github.com/exec-kernel/execkernel).**

Expose the graph-based execution engine to remote PHP and JavaScript clients. The service uses Slim, PHP and SQLite-backed sessions.

It provides graph inspection, session creation, controlled transitions, status, resume and deletion. The bundled Docker configuration uses Nginx and PHP-FPM, with a deployment access token and loopback binding by default.

## Quick start

Requirements: Git, Docker with Compose, Bash and Python 3. To build the service from source, place checkouts of `execkernel` and `execkernel-api` in sibling directories.

From the API repository root, with port 14320 available:

```bash
export EXECKERNEL_API_IMAGE=execkernel-api:quickstart
export EXECKERNEL_WEB_IMAGE=execkernel-web:quickstart
export EXECKERNEL_PORT=14320

mkdir -m 700 .secrets
python3 -c 'import secrets; print(secrets.token_hex(32))' > .secrets/api-token
chmod 444 .secrets/api-token
printf '{}\n' > .secrets/composer-auth.json

bash deploy/build-local.sh ../execkernel
docker compose -p execkernel-quickstart up -d --no-build --wait
python3 examples/http-quickstart.py
# Terminal node: 2
```

The build uses the exact engine commit pinned in the Composer lock. That commit must exist in the sibling `execkernel` checkout's Git history. The [HTTP example](examples/http-quickstart.py) starts the [bundled graph](resources/graphs/demo.json), chooses a transition, resumes the terminal session and deletes it.

The token is generated locally and mounted as a secret; never commit it. Stop this demo with:

```bash
docker compose -p execkernel-quickstart down
```

The named SQLite volume is retained. Add `-v` only if you intentionally want to remove this demo's data.

## Optional demos

The Docker browser demo is disabled by default. To enable it, set `EXECKERNEL_DEMO_UI=1` for the web service. The UI at `/` calls the same token-protected, SQLite-backed API; it does not switch the runtime. Set it back to `0` and recreate the web container to disable the UI.

The source checkout's `public/index.php` is a separate, local-only in-memory example. It requires `EXECKERNEL_DEMO_BOOTSTRAP=1` and is not the Docker runtime. Do not expose it as a production service.

## Documentation

Follow the [HTTP API Quick Start](docs/en/getting-started/http-api-quickstart.md) for your first integration. See [Docker deployment](docs/en/production/docker-deployment.md) for service configuration and the [HTTP endpoint reference](docs/en/reference/http-api-endpoints.md) for request and response contracts.

## Integration and status

HTTP session context is a flat object with string keys and scalar values (strings, booleans and finite numbers). Nested objects, arrays and null values are rejected.

Use the PHP or JavaScript SDK in the [ExecKernel repository](https://github.com/exec-kernel/execkernel). The API is a single-instance deployment, not a multi-tenant authorization service. Use a trusted private network or appropriately configured TLS ingress for remote access.

Version: v0.2.0. PHP 8.2/8.3, HTTP integration and isolated deployment checks run in CI.

[MIT License](LICENSE) · [Third-party notices](THIRD_PARTY_NOTICES.md)
