#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
# Requires installed Composer dependencies, Docker and Node. Bind only loopback.
image="${EXECKERNEL_TEST_IMAGE:-execkernel-ci-php:8.2}"
container="$(docker run --rm -d --user "$(id -u):$(id -g)" \
  -e EXECKERNEL_SMOKE_DB=/tmp/execkernel-smoke.sqlite \
  -v "$PWD:/app:ro" -w /app -p 127.0.0.1::8080 --entrypoint sh "$image" -c \
  'set -e; php -r '\''$pdo = new PDO("sqlite:" . getenv("EXECKERNEL_SMOKE_DB")); $pdo->exec(file_get_contents("database/migrations/001_create_execkernel_sessions.sql").file_get_contents("database/migrations/002_session_conditional_persistence.sql"));'\''; exec php -S 0.0.0.0:8080 -t public tests/Integration/sdk-http-router.php')"
cleanup() { docker rm -f "$container" >/dev/null 2>&1 || true; }
trap cleanup EXIT
port="$(docker port "$container" 8080/tcp | sed 's/.*://')"
url="http://127.0.0.1:$port"
for attempt in $(seq 1 30); do
  if curl -fsS "$url/healthz" >/dev/null 2>&1; then break; fi
  sleep 0.2
done
curl -fsS "$url/healthz" >/dev/null
test "$(curl -sS -o /dev/null -w '%{http_code}' "$url/internal/metrics")" = 404
docker exec "$container" php tests/Integration/sdk-php.php http://127.0.0.1:8080
node tests/Integration/sdk-js.cjs "$url"
