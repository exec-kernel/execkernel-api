#!/usr/bin/env bash
# Use unique isolated Compose resources; never point this at an existing stack.
set -euo pipefail
cd "$(dirname "$0")/../.."
root="$(mktemp -d)"
project="execkernel-audit-$(basename "$root" | tr '[:upper:].' '[:lower:]-')"
export EXECKERNEL_API_IMAGE="${EXECKERNEL_AUDIT_API_IMAGE:-execkernel-api:integration-test}"
export EXECKERNEL_WEB_IMAGE="${EXECKERNEL_AUDIT_WEB_IMAGE:-execkernel-web:integration-test}"
# Refuse release tags. These must be explicitly built audit images.
test "$EXECKERNEL_API_IMAGE" != execkernel-api:local
test "$EXECKERNEL_WEB_IMAGE" != execkernel-web:local
export EXECKERNEL_BIND=127.0.0.1
export EXECKERNEL_PORT="$(python3 -c 'import socket; s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1])')"
export EXECKERNEL_SESSION_TTL_SECONDS=86400
# Exercise the Compose default before toggling the browser UI.
unset EXECKERNEL_DEMO_UI
export EXECKERNEL_API_TOKEN_FILE="$root/api-token"
export EXECKERNEL_COMPOSER_AUTH_FILE="$root/composer-auth.json"
python3 - "$EXECKERNEL_API_TOKEN_FILE" <<'PY'
import secrets,sys
from pathlib import Path
Path(sys.argv[1]).write_text(secrets.token_hex(32))
PY
chmod 444 "$EXECKERNEL_API_TOKEN_FILE"
printf '{}\n' > "$EXECKERNEL_COMPOSER_AUTH_FILE"
: > "$root/audit.env"
compose() { docker compose --env-file "$root/audit.env" -p "$project" -f compose.yaml "$@"; }
cleanup() { compose down -v --remove-orphans >/dev/null 2>&1 || true; rm -rf "$root"; }
trap cleanup EXIT
url="http://127.0.0.1:$EXECKERNEL_PORT"
echo "Isolated project: $project (loopback)"
compose up -d --no-build --wait --wait-timeout 60
compose ps
api_id="$(compose ps -q api)"
web_id="$(compose ps -q web)"
# Inspect the running containers (not merely the image configuration).
docker inspect --format '{{.Config.User}} {{.HostConfig.ReadonlyRootfs}} {{json .HostConfig.CapDrop}} {{json .HostConfig.SecurityOpt}} {{json .NetworkSettings.Ports}}' "$api_id" "$web_id"
test "$(docker inspect --format '{{.HostConfig.ReadonlyRootfs}}' "$api_id")" = true
test "$(docker inspect --format '{{.HostConfig.ReadonlyRootfs}}' "$web_id")" = true
test -z "$(docker port "$api_id" 9000/tcp 2>/dev/null || true)"
docker network inspect --format '{{.Internal}}' "${project}_backend" | grep -qx true
expected_ref="$(python3 -c 'import json;print(next(p for p in json.load(open("composer.lock"))["packages"] if p["name"]=="execkernel/execkernel")["source"]["reference"])')"
compose exec -T api php -r 'require "/app/vendor/autoload.php";if(Composer\InstalledVersions::getReference("execkernel/execkernel")!==$argv[1]||class_exists("PHPUnit\\Framework\\TestCase"))exit(1);echo "Exact locked production engine, no PHPUnit PASS\n";' "$expected_ref"
python3 tests/Integration/deployment-audit.py "$url" "$root" seed
# Toggle only the web service. Neither the API container nor its SQLite
# session is replaced, and neither mode grants access without the token.
compose logs --no-color --no-log-prefix web > "$root/logs-web-before-demo"
export EXECKERNEL_DEMO_UI=1
compose up -d --no-build --no-deps --wait --wait-timeout 60 web
test "$(compose ps -q api)" = "$api_id"
python3 tests/Integration/deployment-audit.py "$url" "$root" demo-on
compose logs --no-color --no-log-prefix web > "$root/logs-web-demo-enabled"
export EXECKERNEL_DEMO_UI=0
compose up -d --no-build --no-deps --wait --wait-timeout 60 web
test "$(compose ps -q api)" = "$api_id"
python3 tests/Integration/deployment-audit.py "$url" "$root" demo-off
# Invalid mode must fail closed, not silently enable demo routes.
for value in invalid true ''; do
    if compose run --rm --no-deps -e "EXECKERNEL_DEMO_UI=$value" web true > "$root/invalid-demo.log" 2>&1; then
        echo "Invalid demo mode unexpectedly accepted" >&2
        exit 1
    fi
    grep -Fq 'EXECKERNEL_DEMO_UI must be 0 or 1.' "$root/invalid-demo.log"
done
echo "Invalid demo modes rejected at startup PASS"

# Use the existing deployment smoke, paced below the configured ingress budget.
python3 deploy/smoke.py --url "$url" --token-file "$EXECKERNEL_API_TOKEN_FILE"
python3 examples/http-quickstart.py --url "$url" --token-file "$EXECKERNEL_API_TOKEN_FILE"
compose exec -T api test -f /app/LICENSE
compose exec -T api test -f /app/THIRD_PARTY_NOTICES.md
compose exec -T api test -f /app/licenses/OpenTelemetry-PHP-LICENSE.txt
compose exec -T api test -f /app/vendor/execkernel/execkernel/LICENSE
compose exec -T web test -f /usr/share/licenses/execkernel-api/LICENSE
# Host JS and PHP SDKs through the real ingress. PHP runs in a network host fixture, not production.
docker run --rm --network host --user "$(id -u):$(id -g)" -v "$PWD:/app:ro" -v "$EXECKERNEL_API_TOKEN_FILE:/fixture-token:ro" -w /app --entrypoint php "${EXECKERNEL_TEST_IMAGE:-execkernel-ci-php:8.3}" tests/Integration/deployment-sdk.php "$url" /fixture-token
node tests/Integration/deployment-sdk.cjs "$url" "$EXECKERNEL_API_TOKEN_FILE"
# SQLite online backup to temporary isolated path; verify the exact restored snapshot independently.
compose exec -T api php -r '
$src=new SQLite3("/var/lib/execkernel/sessions.sqlite",SQLITE3_OPEN_READONLY);
$dst=new SQLite3("/tmp/integration-backup.sqlite");
if(!$src->backup($dst))exit(1);
$dst->close();$src->close();echo "SQLite online backup PASS\n";'
compose exec -T api cat /tmp/integration-backup.sqlite > "$root/backup.sqlite"
test -s "$root/backup.sqlite"
docker run --rm --network none --user "$(id -u):$(id -g)" -v "$PWD:/app:ro" -v "$root:/fixture" -w /app --entrypoint php "${EXECKERNEL_TEST_IMAGE:-execkernel-ci-php:8.3}" -r '
require "/app/vendor/autoload.php";
$p=ExecKernelApi\Infrastructure\Deployment\SqliteDatabase::connect("/fixture/backup.sqlite");
ExecKernelApi\Infrastructure\Deployment\SqliteDatabase::assertReady($p,"/app/database/migrations");
$expected=json_decode(file_get_contents("/fixture/state.json"),true,512,JSON_THROW_ON_ERROR);
$s=(new ExecKernelApi\Infrastructure\Session\PdoSessionStore($p))->load($expected["id"]);
if($s===null||$s->state->toArray()!==$expected["state"]||$p->query("PRAGMA integrity_check")->fetchColumn()!=="ok")exit(1);
echo "Independent restored backup: exact typed snapshot and ledger PASS\n";'
# Drift the ledger only on this disposable database. Restore the canonical checksum afterwards.
compose exec -T api php -r '$p=new PDO("sqlite:/var/lib/execkernel/sessions.sqlite");$p->exec("UPDATE schema_migrations SET sha256=\x27fixture-drift\x27 WHERE name LIKE \x27001%\x27");'
python3 tests/Integration/deployment-audit.py "$url" "$root" unavailable
compose exec -T api php -r '$p=new PDO("sqlite:/var/lib/execkernel/sessions.sqlite");$q=$p->prepare("UPDATE schema_migrations SET sha256=? WHERE name LIKE \x27001%\x27");$q->execute([hash_file("sha256","/app/database/migrations/001_create_execkernel_sessions.sql")]);'
compose logs --no-color --no-log-prefix > "$root/logs-before-restart"
compose stop api
python3 tests/Integration/deployment-audit.py "$url" "$root" unavailable
# Recreate both services from the same images and isolated named volume.
compose down
compose up -d --no-build --wait --wait-timeout 60
python3 tests/Integration/deployment-audit.py "$url" "$root" recover
python3 tests/Integration/deployment-audit.py "$url" "$root" rate
# Check routine application and ingress logs without printing raw fixture secrets.
compose logs --no-color --no-log-prefix > "$root/logs-after-restart"
python3 - "$root" <<'PY'
import json,sys
from pathlib import Path
d=Path(sys.argv[1])
text='\n'.join((d/name).read_text() for name in [
    'logs-web-before-demo','logs-web-demo-enabled','logs-before-restart','logs-after-restart'
])
for value in [(d/'api-token').read_text().strip(),json.loads((d/'state.json').read_text())['id'],'fixture-private-context']:
    assert value not in text, 'Sensitive fixture value in routine logs'
# PHP JSON encoding can escape slashes; examine structured entries, not raw substrings.
entries=[]
for line in text.splitlines():
    start=line.find('{')
    if start<0: continue
    try: entry,_=json.JSONDecoder().raw_decode(line[start:])
    except (ValueError,TypeError): continue
    if isinstance(entry,dict) and 'endpoint' in entry: entries.append(entry)
assert any(e.get('endpoint')=='/execkernel/sessions/{session_id}/status' for e in entries), ('Route template missing',len(entries))
print('Routine log privacy: no fixture token/context/session identifier, bounded route template PASS')
PY
echo "ISOLATED COMPOSE GATE PASS"
