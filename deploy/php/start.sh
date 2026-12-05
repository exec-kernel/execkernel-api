#!/bin/sh
set -eu
umask 0077
php /app/deploy/preflight.php
exec "$@"
