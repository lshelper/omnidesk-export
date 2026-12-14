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
export OMNIDESK_OUTPUT="${OMNIDESK_OUTPUT:-$PWD/exports}"
mkdir -p "$OMNIDESK_OUTPUT"

exec docker compose run --rm --build "$client" "$@"
