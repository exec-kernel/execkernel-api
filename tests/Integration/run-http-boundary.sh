#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
image="${EXECKERNEL_TEST_IMAGE:-execkernel-ci-php:8.2}"
container="$(docker run --rm -d --user "$(id -u):$(id -g)" \
  -e EXECKERNEL_SMOKE_DB=/tmp/execkernel-boundary.sqlite \
  -v "$PWD:/app:ro" -w /app -p 127.0.0.1::8080 --entrypoint sh "$image" -c \
  'set -e; php -r '\''$pdo=new PDO("sqlite:".getenv("EXECKERNEL_SMOKE_DB"));$pdo->exec(file_get_contents("database/migrations/001_create_execkernel_sessions.sql").file_get_contents("database/migrations/002_session_conditional_persistence.sql"));'\''; exec php -S 0.0.0.0:8080 -t public tests/Integration/http-boundary-router.php')"
trap 'docker rm -f "$container" >/dev/null 2>&1 || true' EXIT
port="$(docker port "$container" 8080/tcp | sed 's/.*://')"
url="http://127.0.0.1:$port"
for attempt in $(seq 1 30); do
  if curl -fsS "$url/healthz" >/dev/null 2>&1; then break; fi
  sleep 0.2
done
curl -fsS "$url/healthz" >/dev/null
test "$(curl -sS -o /dev/null -w '%{http_code}' "$url/internal/metrics")" = 404
docker exec "$container" php tests/Integration/http-boundary-php.php http://127.0.0.1:8080
node tests/Integration/http-boundary-js.cjs "$url"
# The raw HTTP parser, including escaped duplicate keys and integer overflow.
python3 - "$url" <<'PY'
import json,sys,urllib.request,urllib.error
base=sys.argv[1]
for raw in ['{"flow":"wire-audit","fl\\u006fw":"wire-audit"}','{"flow":"wire-audit","context":{"n":9223372036854775808}}','{"flow":"wire-audit","context":{"n":1e999}}','{"flow":"wire-audit","lang":null}','{"flow":"wire-audit","context":{"_integrity":"fixture-private"}}']:
    req=urllib.request.Request(base+'/execkernel/session/start',raw.encode(),{'Content-Type':'application/json','X-Trace-Id':'raw-b-audit'})
    try:
        urllib.request.urlopen(req,timeout=5)
        raise AssertionError('Invalid body accepted')
    except urllib.error.HTTPError as e:
        assert e.code==400
        body=json.load(e)
        assert body['error']['code']==('EK-SEC-CTX-001' if '_integrity' in raw else 'EK-INPUT-400')
        assert body['error']['details']['trace_id']==e.headers['X-Trace-Id']=='raw-b-audit'
        assert 'fixture-private' not in str(body)
print('Raw HTTP: duplicate/escaped fields, overflow, nonfinite, null language and reserved context rejected — OK')
PY
