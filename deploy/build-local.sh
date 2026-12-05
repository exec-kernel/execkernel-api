#!/usr/bin/env bash
# Alternative local build: use the exact locked Git tree instead of GitHub credentials.
set -euo pipefail
cd "$(dirname "$0")/.."
core="$(realpath "${1:-../execkernel}")"
ref="$(python3 - <<'PY'
import json
p=next(p for p in json.load(open('composer.lock'))['packages'] if p['name']=='execkernel/execkernel')
assert p['dist']['type']=='zip'
assert p['source']['reference']==p['dist']['reference']
print(p['source']['reference'])
PY
)"
git -C "$core" cat-file -e "$ref^{commit}"
tmp="$(mktemp -d)"
trap 'rm -f "$tmp/core.zip"; rmdir "$tmp"' EXIT
git -C "$core" archive --format=zip --prefix="execkernel-$ref/" "$ref" > "$tmp/core.zip"
echo "Building from locked local engine commit $ref"
docker build --target api --build-context "core_dist=$tmp" -t "${EXECKERNEL_API_IMAGE:-execkernel-api:local}" .
docker build --target web -t "${EXECKERNEL_WEB_IMAGE:-execkernel-web:local}" .
