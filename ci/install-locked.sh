#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
version="${1:?PHP version required}"
image="${EXECKERNEL_TEST_IMAGE:-execkernel-ci-php:$version}"
# A clean worktree and disposable cache; no preinstalled vendor.
test ! -e vendor
cache="$(mktemp -d)"
trap 'rm -rf "$cache"' EXIT
mkdir -p "$cache/home" "$cache/files/execkernel/execkernel"
# An explicit engine checkout can provide the exact locked Git revision.
# Seed only that package archive; Composer still installs its locked dependencies.
# No credentials or preinstalled vendor directory are copied into the checkout.
if [[ -n "${EXECKERNEL_ENGINE_SOURCE:-}" ]]; then
  read -r ref key < <(python3 - <<'PY'
import hashlib,json
p=next(p for p in json.load(open('composer.lock'))['packages'] if p['name']=='execkernel/execkernel')
assert p['source']['reference']==p['dist']['reference']
assert p['dist']['type']=='zip'
print(p['source']['reference'],hashlib.sha1(p['dist']['url'].encode()).hexdigest())
PY
)
  git -C "$EXECKERNEL_ENGINE_SOURCE" cat-file -e "$ref^{commit}"
  git -C "$EXECKERNEL_ENGINE_SOURCE" archive --format=zip --prefix="execkernel-$ref/" "$ref" > "$cache/files/execkernel/execkernel/$key.zip"
fi
docker run --rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/cache/home -e COMPOSER_CACHE_DIR=/cache -v "$cache:/cache" -v "$PWD:/app" -w /app --entrypoint sh "$image" -ec '
 composer install --no-interaction --no-progress --prefer-dist --no-scripts --no-plugins
 composer check-platform-reqs
 composer dump-autoload --optimize --strict-psr --no-interaction --no-scripts --no-plugins
'
