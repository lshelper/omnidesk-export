#!/bin/sh
# Use real Compose interpolation, but inspect the mount instead of starting a client.
set -eu
cd "$(dirname "$0")/.."
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cp docker-run.sh compose.yaml "$work/"
export REAL_DOCKER="$(command -v docker)"
export PATH="$work:$PATH"
unset COMPOSE_FILE COMPOSE_ENV_FILES COMPOSE_DISABLE_ENV_FILE OMNIDESK_OUTPUT BASE MISSING_OUTPUT_TEST_VAR
cat >"$work/docker" <<'DRIVER'
#!/bin/sh
set -eu
if [ "$1" = compose ] && [ "$2" = run ]; then
    "$REAL_DOCKER" compose config --format json "$5" | python3 -c '
import json, os, stat, sys
from pathlib import Path
service = json.load(sys.stdin)["services"][sys.argv[1]]
mount, = [v for v in service["volumes"] if v["target"] == "/exports"]
path = Path(mount["source"])
assert path.resolve() == Path(os.environ["EXPECTED"]).resolve(), path
assert path.is_dir() and stat.S_IMODE(path.stat().st_mode) == 0o700, path
' "$5"
else
    exec "$REAL_DOCKER" "$@"
fi
DRIVER
chmod +x "$work/docker"
printf '%s\n' 'BASE=local data' 'OMNIDESK_OUTPUT="./${BASE}/выгрузки"' >"$work/.env"
EXPECTED="$work/local data/выгрузки" "$work/docker-run.sh" php --help
test ! -e "$work/exports"
EXPECTED="$work/local data/выгрузки" "$work/docker-run.sh" go --help
EXPECTED="$work/override" OMNIDESK_OUTPUT="$work/override" "$work/docker-run.sh" go --help
EXPECTED="$work/exports" OMNIDESK_OUTPUT='' "$work/docker-run.sh" php --help
rmdir "$work/exports"
rm "$work/.env"
EXPECTED="$work/exports" "$work/docker-run.sh" go --help
rmdir "$work/exports"
printf '%s\n' 'OMNIDESK_OUTPUT=${MISSING_OUTPUT_TEST_VAR:?missing output}' >"$work/.env"
if "$work/docker-run.sh" php --help >"$work/error.log" 2>&1; then
    echo "Expected Compose interpolation to fail" >&2
    exit 1
fi
test ! -e "$work/exports"
echo 'Docker output paths OK'
