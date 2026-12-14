#!/bin/sh
set -eu

case "${1:-}" in
    php|go)
        client=$1
        shift
        ;;
    *)
        echo "Usage: $0 php|go [--help | --from=YYYY-MM-DD --to=YYYY-MM-DD ...]" >&2
        exit 2
        ;;
esac

cd "$(dirname "$0")"
umask 077
export EXPORT_UID="$(id -u)"
export EXPORT_GID="$(id -g)"

# Resolve .env and shell overrides exactly as Compose does. Filter the output
# before capturing it: the full interpolation environment contains secrets.
# Carry failure through the pipe even on POSIX shells without pipefail.
output=$(
    { docker compose config --environment && echo "compose-config-ok"; } |
        awk '
            /^OMNIDESK_OUTPUT=/ {
                if (++matches > 1) exit 1
                output = substr($0, length("OMNIDESK_OUTPUT=") + 1)
            }
            END {
                if ($0 != "compose-config-ok" || matches > 1) exit 1
                print output
            }
        '
)
case "${output:-./exports}" in
    /*) ;;
    '~/'*) output="$HOME/${output#*/}" ;;
    *) output="$PWD/${output:-./exports}" ;;
esac
mkdir -p "$output"

exec docker compose run --rm --build "$client" "$@"
