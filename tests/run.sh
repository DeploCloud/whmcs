#!/bin/sh
# Runs the bench in throwaway containers, a part of the tests in each. With DEPLO_URL and DEPLO_KEY it
# calls a real Deplo instead of the stand-in, in one container.
set -eu
root=$(cd "$(dirname "$0")/.." && pwd)
version=${WHMCS:-9.1}
# Libraries and themes of each version: tests/whmcs/spec/environment.md, E2, E4, E5, E48
case $version in
  8.13) default_php=8.1 libraries="illuminate/database:7.12.0 smarty/smarty:3.1.48" tag=v8.13.9-release.1 themes="six twenty-one" ;;
  9.0) default_php=8.3 libraries="illuminate/database:9.48.0 smarty/smarty:4.5.3" tag=v9.0.11-release.1 themes="six twenty-one nexus" ;;
  9.1) default_php=8.4 libraries="illuminate/database:9.48.0 smarty/smarty:4.5.3" tag=v9.1.3-release.1 themes="six twenty-one nexus" ;;
  *) echo "WHMCS is 8.13, 9.0 or 9.1" >&2; exit 2 ;;
esac
php=${PHP:-$default_php}
libraries=${LIBRARIES:-$libraries}
image=deplo-whmcs-bench:$version-$php-$(printf %s "$libraries" | cksum | cut -d' ' -f1)
parts=${PARTS:-${1:+1}}
parts=${parts:-8}
network=none
# A Docker that remaps users refuses the network of the host: give a NETWORK of its own.
[ -z "${DEPLO_URL:-}" ] || { parts=1; network=${NETWORK:-host}; }
docker build -q -t "$image" --build-arg "PHP=$php" --build-arg "LIBRARIES=$libraries" --build-arg "THEMES_TAG=$tag" \
  --build-arg "THEMES=$themes" "$root/tests" >/dev/null

out=$(mktemp -d)
trap 'rm -rf "$out"' EXIT
part() {
  docker run --rm --init --memory 512m --network "$network" -e "PART=$1/$parts" -e "WHMCS_VERSION=$version" \
    -e DEPLO_URL -e DEPLO_KEY -e DEPLO_PRODUCT -e DEPLO_BIGGER_PRODUCT -e DEPLO_CALLBACK_SECRET -e CALLBACK_PORT \
    -v "$root/modules:/whmcs/modules:ro" -v "$root/tests/whmcs/init.php:/whmcs/init.php:ro" \
    -v "$root/tests:/tests:ro" ${DOCKER_ARGS:-} "$image" php /tests/run.php "$2"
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
