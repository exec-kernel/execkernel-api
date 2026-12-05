#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
image="${EXECKERNEL_TEST_IMAGE:-execkernel-ci-php:8.2}"
dir="$(mktemp -d)"
trap 'rm -rf "$dir"' EXIT
run() {
 docker run --rm --network none --user "$(id -u):$(id -g)" -v "$PWD:/app:ro" -v "$dir:/state" -w /app --entrypoint php "$image" tests/Integration/persistence-race.php /state "$1"
}
run seed
run a > "$dir/a.log" 2>&1 & pa=$!
run b > "$dir/b.log" 2>&1 & pb=$!
rc=0
wait "$pa" || rc=1
wait "$pb" || rc=1
cat "$dir/a.log" "$dir/b.log"
test "$rc" = 0
run verify
