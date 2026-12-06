#!/bin/sh
set -eu
umask 0077

case "${EXECKERNEL_DEMO_UI-0}" in
    0) : > /tmp/execkernel-demo.conf ;;
    1) cat /etc/nginx/execkernel-demo-enabled.conf > /tmp/execkernel-demo.conf ;;
    *) echo 'EXECKERNEL_DEMO_UI must be 0 or 1.' >&2; exit 1 ;;
esac

exec "$@"
