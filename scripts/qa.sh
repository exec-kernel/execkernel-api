#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
bash ci/php-check.sh "${1:-8.2}"
