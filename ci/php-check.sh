#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
version="${1:?PHP version required}"
export EXECKERNEL_TEST_IMAGE="${EXECKERNEL_TEST_IMAGE:-execkernel-ci-php:$version}"
docker build --build-arg "PHP_VERSION=$version" -t "$EXECKERNEL_TEST_IMAGE" -f tests/Integration/Dockerfile tests/Integration
bash ci/install-locked.sh "$version"
docker run --rm --network none --user "$(id -u):$(id -g)" -v "$PWD:/app:ro" -w /app --entrypoint php "$EXECKERNEL_TEST_IMAGE" vendor/bin/phpunit --do-not-cache-result --fail-on-warning --fail-on-deprecation --fail-on-phpunit-deprecation
node --test vendor/execkernel/execkernel/Application/sdk/js/tests/*.test.js
# Exercise the installed Composer binary proxy, not the library checkout.
docker run --rm --network none --user "$(id -u):$(id -g)" -v "$PWD:/app:ro" -w /app --entrypoint php "$EXECKERNEL_TEST_IMAGE" vendor/bin/execkernel validate vendor/execkernel/execkernel/examples/eligibility.json --json
docker run --rm --network none --user "$(id -u):$(id -g)" -v "$PWD:/app:ro" -w /app --entrypoint php "$EXECKERNEL_TEST_IMAGE" vendor/bin/execkernel scaffold list --format=json --json
bash tests/Integration/run-http-smoke.sh
bash tests/Integration/run-http-boundary.sh
bash tests/Integration/run-persistence-race.sh
git diff --exit-code -- composer.lock
