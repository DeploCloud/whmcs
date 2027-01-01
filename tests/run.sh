#!/bin/sh
# Runs the bench in throwaway containers, a part of the tests in each. With DEPLO_URL and DEPLO_KEY it
# calls a real Deplo instead of the stand-in, in one container.
set -eu
root=$(cd "$(dirname "$0")/.." && pwd)
php=${PHP:-8.1}
image=deplo-whmcs-bench:$php
parts=${PARTS:-8}
network=none
[ -z "${1:-}" ] || parts=1
[ -z "${DEPLO_URL:-}" ] || { parts=1; network=host; }
if [ -n "${LIBRARIES:-}" ]; then
  image=$image-$(printf %s "$LIBRARIES" | cksum | cut -d' ' -f1)
  docker build -q -t "$image" --build-arg "PHP=$php" --build-arg "LIBRARIES=$LIBRARIES" "$root/tests" >/dev/null
else
  docker build -q -t "$image" --build-arg "PHP=$php" "$root/tests" >/dev/null
fi

out=$(mktemp -d)
trap 'rm -rf "$out"' EXIT
part() {
  docker run --rm --memory 512m --network "$network" -e "PART=$1/$parts" \
    -e DEPLO_URL -e DEPLO_KEY -e DEPLO_PRODUCT -e DEPLO_BIGGER_PRODUCT -e DEPLO_CALLBACK_SECRET -e CALLBACK_PORT \
    -v "$root/modules:/whmcs/modules:ro" -v "$root/tests/whmcs/init.php:/whmcs/init.php:ro" \
    -v "$root/tests/whmcs/Queue.php:/whmcs/Queue.php:ro" \
    -v "$root/tests:/tests:ro" "$image" php /tests/run.php "$2"
}
if [ "$parts" = 1 ]; then
  part 0 "${1:-}"
  exit
fi
pids=
for i in $(seq 0 $((parts - 1))); do
  part "$i" "${1:-}" >"$out/$i" 2>&1 &
  pids="$pids $!"
done
failed=0
for pid in $pids; do wait "$pid" || failed=1; done
cat "$out"/*
exit $failed
