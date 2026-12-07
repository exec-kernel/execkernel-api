---
title: "HTTP API quick start"
description: "Run the API with Docker and drive a session with curl."
---

The HTTP API runs the engine as its own service, which is the way to go if your application is not written in PHP or if several applications share the same processes. The service loads the graphs and stores the sessions; your application only sends choices.

To run the API, you need Docker and Docker Compose. No local PHP installation or repository checkout is required.

This quick start uses `openssl` to generate an API token and `curl` to send HTTP requests.

## Prepare the service

Create a project directory:

```bash
mkdir execkernel-tutorial
cd execkernel-tutorial
mkdir graphs
chmod 755 graphs
```

Save these two files:

- [compose.yaml](https://docs.execkernel.org/examples/getting-started/compose.yaml) in the project directory.
- [delivery-options.json](https://docs.execkernel.org/examples/getting-started/delivery-options.json) in `graphs/`. This is the definition from [Your first graph](https://docs.execkernel.org/getting-started/first-graph/).

The Compose file uses the versioned images `execkernel/api:{{API_VERSION}}` and `execkernel/web:{{API_VERSION}}`, a private backend network and a named volume for SQLite. It binds the HTTP entry point to loopback by default. Keep the image versions aligned with the API release you intend to run.

Create a service token and ensure the graph and token files are readable inside the non-root containers:

```bash
chmod 644 graphs/delivery-options.json
mkdir -p .secrets
chmod 700 .secrets
(umask 077; test -e .secrets/api-token || openssl rand -hex 32 > .secrets/api-token)
chmod 444 .secrets/api-token
```

The token file is readable by the container; its host directory restricts access. Keep the token out of Git and browser code.

## Start the service

```bash
docker compose pull
docker compose up -d --no-build --wait

export EXECKERNEL_BASE_URL=http://127.0.0.1:4320
export EXECKERNEL_API_TOKEN="$(cat .secrets/api-token)"
curl --fail --silent --show-error "$EXECKERNEL_BASE_URL/healthz"
```

A response containing `"status":"ok"` means the service is ready. API requests need the Bearer token; the health check does not.

## Start a session

We start with home delivery unavailable, to see how a blocked choice looks:

```bash
curl --silent --show-error "$EXECKERNEL_BASE_URL/execkernel/session/start" \
  -H "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"flow":"delivery-options","lang":"en","context":{"delivery_available":false}}'
```

The response contains a `session_id` to keep, the `state` of the execution and a `payload` with the title and choices to display. Edge `20` appears with `"availability":"blocked"`. Store the identifier for the next calls:

```bash
SESSION_ID=paste-the-session-id-here
```

## Make a choice

Send the session ID and the edge the customer picked, here collection:

```bash
curl --silent --show-error "$EXECKERNEL_BASE_URL/execkernel/session/next" \
  -H "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d "{\"session_id\":\"$SESSION_ID\",\"edge_id\":10}"
```

The state moves to node `2` and the payload becomes `terminal`, with the message to show. Had you requested edge `20` from node `1` with delivery unavailable, the candidate API would have rejected the choice with HTTP 403 (response abbreviated):

```json
{"error":{"code":"EK-SEC-NAV-002","message":"Edge blocked by security conditions."}}
```

Use `error.code` to identify a rejection rather than matching its diagnostic text. The response also carries a trace ID.

## Come back later

A later request can recover the session with just its identifier, as long as it has not expired (24 hours by default):

```bash
curl --silent --show-error "$EXECKERNEL_BASE_URL/execkernel/session/resume" \
  -H "Authorization: Bearer $EXECKERNEL_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d "{\"session_id\":\"$SESSION_ID\"}"
```

## If something fails

| Symptom | Check |
| --- | --- |
| Container does not start | `docker compose logs api web`; check that the token and graph file are readable |
| `401` | The token matches `.secrets/api-token` |
| `EK-API-004` | The file is in the mounted folder and `flow` matches `graph_code` |
| Port in use | Set `EXECKERNEL_PORT` and update the base URL |

To stop the service, run `docker compose down`. The session volume is kept; do not use `down -v` if you want to retain it. With it running, try the [PHP](https://docs.execkernel.org/getting-started/remote-php-quickstart/) or [JavaScript](https://docs.execkernel.org/getting-started/javascript-typescript-quickstart/) client.
