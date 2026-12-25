#!/bin/sh
# Runs the bench in a throwaway container. With DEPLO_URL and DEPLO_KEY it calls a real Deplo instead
# of the stand-in.
set -eu
root=$(cd "$(dirname "$0")/.." && pwd)
network=none
[ -z "${DEPLO_URL:-}" ] || network=host
exec docker run --rm --memory 512m --network "$network" \
  -e DEPLO_URL -e DEPLO_KEY -e DEPLO_PRODUCT -e DEPLO_BIGGER_PRODUCT \
  -v "$root/modules:/whmcs/modules:ro" -v "$root/tests/whmcs/init.php:/whmcs/init.php:ro" \
  -v "$root/tests:/tests:ro" \
  "${PHP_IMAGE:-php:8.1-cli-alpine}" php /tests/run.php "$@"
