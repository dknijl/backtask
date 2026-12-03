#!/usr/bin/env bash
set -euo pipefail
umask 077
dist=$(cd "$(dirname "$0")" && pwd)
case "$(docker info --format '{{.Architecture}}')" in
    arm64|aarch64)
        arch=arm64
        digest=86c0f91c940d8871368e5d5257cd3d6821c6badee975d457db23889457619ace
        config=89322e628bfa03381fca4df9b467f3c794079f330cae3f1278df53ce9a820f71 ;;
    x86_64|amd64)
        arch=amd64
        digest=56fb8b810c55d2a1dac958139a2c7c8c9d798956a10e1bc7609c659fb45673d5
        config=7ce16e791e4d951cddc733f18b7cb136cbff916382d93177dad08be701407713 ;;
    *) echo "Unsupported v1.5.1 AIO architecture." >&2; exit 2 ;;
esac
reference="makeplane/plane-aio-community@sha256:$digest"
tag="plane-aio-migration:v1.5.1-$arch"
verified() {
    local id
    id=$(docker image inspect --format '{{.Id}}' "$1" 2>/dev/null) || return 1
    # Containerd and classic Docker image stores expose the manifest and config IDs respectively.
    [[ $id == "sha256:$digest" || $id == "sha256:$config" ]]
}
case ${1:-migrate} in
    image) echo "$reference"; exit 0 ;;
    bundle-image)
        output=${2:?Pass the path of a new image archive.}
        [[ ! -e "$output" ]]
        if ! verified "$tag"; then
            verified "$reference" || { echo "Preload $reference first." >&2; exit 1; }
            if docker image inspect "$tag" >/dev/null 2>&1; then echo "$tag already points to another image." >&2; exit 1; fi
            docker image tag "$reference" "$tag"
        fi
        tmp=$(mktemp "${output}.XXXXXXXX")
        trap 'rm -f "$tmp"' EXIT
        docker image save "$tag" | gzip -1 > "$tmp"
        mv "$tmp" "$output"
        exit 0 ;;
    migrate) ;;
    *) echo "Usage: aio-upgrade.sh [image | bundle-image NEW_ARCHIVE | migrate]" >&2; exit 2 ;;
esac
: "${PLANE_AIO_ENV_FILE:?Set the original v1.5.1 AIO environment file.}"
: "${PLANE_AIO_COPY_URL:?Set the PostgreSQL URL of the independently restored copy.}"
: "${PLANE_AIO_COPY_BUCKET:?Set the bucket containing the restored objects.}"
export PLANE_AIO_COPY_URL PLANE_AIO_COPY_BUCKET
if verified "$reference"; then image=$reference
elif verified "$tag"; then image=$tag
else echo "Preload the retained v1.5.1 AIO image for $arch." >&2; exit 1
fi
temp=$(mktemp -d)
container=""
cleanup() {
    if [[ -n "$container" ]]; then docker rm "$container" >/dev/null || :; fi
    rm -rf "$temp"
}
trap cleanup EXIT
if [[ -f "$dist/v151-migrations.tgz" ]]; then
    tar -xzf "$dist/v151-migrations.tgz" -C "$temp"
else
    source "$dist/distribution.sh"
    pack_v151 "$temp/v151-migrations.tgz"
    tar -xzf "$temp/v151-migrations.tgz" -C "$temp"
fi
container=$(docker create --pull never --network "${PLANE_AIO_NETWORK:-bridge}" --env-file "$PLANE_AIO_ENV_FILE" \
    -e PLANE_AIO_COPY_URL -e PLANE_AIO_COPY_BUCKET --entrypoint sh "$image" -ec '
    if [ "$PLANE_AIO_COPY_BUCKET" = "$AWS_S3_BUCKET_NAME" ]; then echo "Select the copied bucket." >&2; exit 1; fi
    export PLANE_AIO_SOURCE_URL="$DATABASE_URL"
    export DATABASE_URL="$PLANE_AIO_COPY_URL" AWS_S3_BUCKET_NAME="$PLANE_AIO_COPY_BUCKET"
    cd /app/backend
    exec python manage.py shell -c "exec(open(\"/tmp/plane-upgrade.py\").read())"
    ')
docker cp "$temp/db/migrations/0126_project_issue_panel_japanese_default.py" "$container:/app/backend/plane/db/migrations/"
docker cp "$temp/license/migrations/0007_disable_instance_telemetry.py" "$container:/app/backend/plane/license/migrations/"
docker cp "$temp/checkpoint.json" "$container:/tmp/plane-checkpoint.json"
docker cp "$dist/aio-upgrade.py" "$container:/tmp/plane-upgrade.py"
docker start -a "$container"
[[ $(docker inspect --format '{{.State.ExitCode}}' "$container") == 0 ]]
