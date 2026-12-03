#!/usr/bin/env sh
set -eu
here=$(cd "$(dirname "$0")" && pwd)
: "${ONLYOFFICE_PREVIEW_SPOOL:=$(cd "$here/../.." && pwd)/storage/framework/plane/onlyoffice}"
: "${PLANE_PREVIEW_UID:=$(id -u)}"
: "${PLANE_PREVIEW_GID:=$(id -g)}"
export ONLYOFFICE_PREVIEW_SPOOL PLANE_PREVIEW_UID PLANE_PREVIEW_GID
umask 077
mkdir -p "$ONLYOFFICE_PREVIEW_SPOOL"
if docker compose version >/dev/null 2>&1; then
    exec docker compose -f "$here/compose.yml" up -d --build --wait
fi
exec docker-compose -f "$here/compose.yml" up -d --build --wait
