#!/usr/bin/env bash
set -euo pipefail
export COPYFILE_DISABLE=1
umask 077

dist=$(cd "$(dirname "$0")" && pwd)
if [[ -f "$dist/native.env" ]]; then default_installation=$dist; else default_installation=$PWD/plane-native; fi
installation=${PLANE_INSTALL_DIR:-$default_installation}
action=${1:-help}
destination=${2:-}
source "$dist/distribution.sh"
die() { echo "$*" >&2; exit 1; }

usage() {
    cat <<'EOF'
PLANE_INSTALL_DIR=/path/to/new-installation install.sh native install
  prepare              write a private, reusable configuration
  build                build the image from this checkout or PLANE_SOURCE_DIR
  install, start       start the configured installation and wait for readiness
  stop, status         stop or inspect this installation
  backup DIRECTORY     save a stopped installation's local data and keys
  restore DIRECTORY    restore into fresh volumes, then start
  bundle DIRECTORY     package the configured images and native installer
  load DIRECTORY       load images from a native offline bundle
Set PLANE_LAYOUT to postgres, standalone (SQLite), or aio (external PostgreSQL), PLANE_PORT and PLANE_NATIVE_IMAGE on prepare.
EOF
}

setting() { sed -n "s/^$1=//p" "$installation/native.env" | head -n 1; }
legacy_value() {
    [[ -n ${PLANE_AIO_ENV_FILE:-} ]] || return 0
    [[ -f "$PLANE_AIO_ENV_FILE" ]] || die "The selected AIO environment file does not exist."
    local raw
    raw=$(sed -n "s/^$1=//p" "$PLANE_AIO_ENV_FILE" | tail -n 1)
    raw=${raw%$'\r'}
    case $raw in
        \'*\'|\"*\") raw=${raw:1:${#raw}-2} ;;
    esac
    printf '%s' "$raw"
}
import_aio() {
    local key value bucket=""
    for key in DATABASE_URL SECRET_KEY APP_KEY AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY AWS_SESSION_TOKEN AWS_REGION AWS_S3_ENDPOINT_URL AWS_S3_BUCKET_NAME SKIP_ENV_VAR EMAIL_HOST EMAIL_PORT EMAIL_FROM EMAIL_HOST_USER EMAIL_HOST_PASSWORD EMAIL_USE_SSL EMAIL_USE_TLS; do
        value=$(legacy_value "$key")
        [[ -n "$value" ]] || value=${!key:-}
        if [[ -n "$value" ]]; then
            [[ "$value" != *$'\n'* ]] || die "Multiline $key is unsupported in native.env."
            if [[ "$key" == AWS_S3_BUCKET_NAME ]]; then bucket=$value; fi
            # Compose literal single quotes preserve dollar signs in existing passwords.
            value=${value//\'/\\\'}
            printf "%s='%s'\n" "$key" "$value"
        fi
    done
    if [[ -n "$bucket" ]]; then echo PLANE_ASSET_DISK=s3; else echo PLANE_ASSET_DISK=local; fi
    if [[ -n ${PLANE_AIO_NETWORK:-} ]]; then
        [[ $PLANE_AIO_NETWORK =~ ^[[:alnum:]][[:alnum:]_.-]*$ ]] || die "Invalid AIO network name."
        echo "PLANE_AIO_NETWORK=$PLANE_AIO_NETWORK"
        echo PLANE_AIO_EXTERNAL_NETWORK=true
    fi
    echo "PLANE_ADOPT_DATABASE=${PLANE_ADOPT_DATABASE:-false}"
}
prepare() {
    mkdir -p "$installation"
    installation=$(cd "$installation" && pwd)
    if [[ -f "$installation/native.env" ]]; then return; fi
    [[ -z "$(find "$installation" -mindepth 1 -maxdepth 1 ! -name .native-operation -print -quit)" ]] || die "Choose an empty native installation directory."
    local default_layout=postgres default_image=plane-native:local
    if [[ -f "$dist/bundle.env" ]]; then
        default_layout=$(sed -n 's/^PLANE_LAYOUT=//p' "$dist/bundle.env")
        default_image=$(sed -n 's/^PLANE_NATIVE_IMAGE=//p' "$dist/bundle.env")
    fi
    local layout=${PLANE_LAYOUT:-$default_layout} port=${PLANE_PORT:-8000} image=${PLANE_NATIVE_IMAGE:-$default_image} url
    [[ $layout == postgres || $layout == standalone || $layout == aio ]] || die "Unknown PLANE_LAYOUT."
    if [[ $layout == aio && -n ${PLANE_AIO_ENV_FILE:-} && ! -f $PLANE_AIO_ENV_FILE ]]; then die "The selected AIO environment file does not exist."; fi
    [[ $port =~ ^[0-9]{1,5}$ ]] && ((10#$port > 0 && 10#$port <= 65535)) || die "Invalid PLANE_PORT."
    [[ $image =~ ^[[:alnum:]][[:alnum:]._:/@-]*$ ]] || die "Invalid PLANE_NATIVE_IMAGE."
    url=${APP_URL:-"http://127.0.0.1:$port"}
    local origin_re='^https?://([[:alnum:].-]+|\[[[:xdigit:]:]+\])(:[0-9]{1,5})?/?$'
    [[ $url =~ $origin_re ]] || die "Set APP_URL to a complete HTTP or HTTPS origin."
    copy_distribution "$installation"
    local tmp
    tmp=$(mktemp "$installation/.env.XXXXXXXX")
    {
        echo "PLANE_LAYOUT=$layout"
        echo "PLANE_ORCHESTRATOR=${PLANE_ORCHESTRATOR:-compose}"
        echo "PLANE_BIND_ADDRESS=127.0.0.1"
        echo "COMPOSE_PROJECT_NAME=plane-native-$(openssl rand -hex 6)"
        echo "PLANE_NATIVE_IMAGE=$image"
        echo "PLANE_PORT=$port"
        echo "APP_URL=$url"
        if [[ $layout != aio || ( -z $(legacy_value APP_KEY) && -z ${APP_KEY:-} ) ]]; then echo "APP_KEY=base64:$(openssl rand -base64 32)"; fi
        echo "DB_PASSWORD=$(openssl rand -hex 24)"
        if [[ $layout == postgres ]]; then
            printf '%s\n' DB_HOST=db DB_DATABASE=plane DB_USERNAME=plane PLANE_ASSET_DISK=local
        fi
        if [[ $layout == aio ]]; then
            import_aio
        fi
    } > "$tmp"
    mv "$tmp" "$installation/native.env"
}
orchestrator() {
    local selected=""
    if [[ -f "$installation/native.env" ]]; then selected=$(setting PLANE_ORCHESTRATOR); fi
    if [[ -z "$selected" && -f "$installation/state-node" ]]; then selected=swarm; fi
    echo "${selected:-compose}"
}
compose() (
    local manifest=compose.yml
    case "$(setting PLANE_LAYOUT)" in standalone) manifest=standalone.yml ;; aio) manifest=aio.yml ;; esac
    local -a cmd=(docker compose)
    if ! docker compose version >/dev/null 2>&1; then cmd=(docker-compose); fi
    local key
    # The installation file owns its credentials even when the calling shell uses another installation.
    while IFS='=' read -r key _; do [[ "$key" =~ ^[A-Z][A-Z0-9_]*$ ]] && unset "$key"; done < "$installation/native.env"
    "${cmd[@]}" --project-name "$(setting COMPOSE_PROJECT_NAME)" --env-file "$installation/native.env" -f "$installation/$manifest" "$@"
)
build_image() {
    local checkout=${PLANE_SOURCE_DIR:-"$dist/../.."}
    [[ -f "$checkout/Dockerfile.laravel" ]] || die "Set PLANE_SOURCE_DIR to the native source checkout."
    docker build --target native -f "$checkout/Dockerfile.laravel" -t "$(setting PLANE_NATIVE_IMAGE)" "$checkout"
}
start() {
    local -a policy=(--pull missing)
    [[ ${PLANE_OFFLINE:-0} != 1 ]] || policy=(--pull never)
    compose up -d --no-build "${policy[@]}" --wait --wait-timeout 180
}
digest() { if command -v sha256sum >/dev/null; then sha256sum "$@"; else shasum -a 256 "$@"; fi; }
new_output() {
    [[ -n "$destination" ]] || die "Pass a new output directory."
    mkdir -m 700 "$destination" || die "Output directory must be new."
}
volumes() {
    if [[ $(setting PLANE_LAYOUT) == standalone ]]; then echo local; else printf '%s\n' database assets; fi
}
local_stores() {
    [[ ${PLANE_ASSET_DISK:-$(setting PLANE_ASSET_DISK)} != s3 ]] || die "Snapshot the external object store together with its PostgreSQL database."
    [[ ${DB_HOST:-$(setting DB_HOST)} == "" || ${DB_HOST:-$(setting DB_HOST)} == db ]] || die "Use the external database's backup procedure."
}
backup() {
    local project volume image
    project=$(setting COMPOSE_PROJECT_NAME)
    image=$(setting PLANE_NATIVE_IMAGE)
    [[ $(setting PLANE_LAYOUT) != aio ]] || die "Snapshot the external AIO database and object store at the same cutover boundary."
    local_stores
    local running containers
    running=$(compose ps --status running -q)
    [[ -z $running ]] || die "Stop this installation before taking a consistent backup."
    containers=$(compose ps -a -q)
    [[ -n $containers ]] || die "No stopped application containers were found for this backup."
    new_output
    cp "$installation/native.env" "$destination/native.env"
    local -a entries=(native.env images.tsv)
    local container
    while read -r container; do
        [[ -z "$container" ]] || docker inspect --format '{{.Config.Image}} {{.Image}}' "$container"
    done <<< "$containers" | sort -u > "$destination/images.tsv"
    while read -r volume; do
        docker volume inspect "${project}_$volume" >/dev/null
        running=$(docker ps -q --filter "volume=${project}_$volume")
        [[ -z $running ]] || die "Stop the remaining containers writing to ${project}_$volume."
        docker run --rm --pull never --network none --user 0:0 --entrypoint tar \
            -v "${project}_$volume:/data:ro" "$image" -czf - -C /data . > "$destination/$volume.tar.gz"
        entries+=("$volume.tar.gz")
    done < <(volumes)
    (cd "$destination" && digest "${entries[@]}" > SHA256SUMS)
}
restore() {
    [[ -n "$destination" && -f "$destination/SHA256SUMS" ]] || die "Pass a completed native backup directory."
    (cd "$destination" && digest -c SHA256SUMS)
    local project volume layout image
    layout=$(sed -n 's/^PLANE_LAYOUT=//p' "$destination/native.env")
    PLANE_LAYOUT=${PLANE_LAYOUT:-$layout} prepare
    [[ $layout == "$(setting PLANE_LAYOUT)" ]] || die "Set PLANE_LAYOUT=$layout for this new installation."
    project=$(setting COMPOSE_PROJECT_NAME)
    local containers
    containers=$(compose ps -a -q)
    [[ -z $containers ]] || die "Restore requires a fresh installation."
    while read -r volume; do
        local name matches
        name="${project}_$volume"
        matches=$(docker volume ls -q --filter "name=$name")
        if grep -Fxq "$name" <<< "$matches"; then die "Restore requires new volumes."; fi
    done < <(volumes)
    local tmp
    tmp=$(mktemp "$installation/.env.XXXXXXXX")
    awk '!/^(COMPOSE_PROJECT_NAME|PLANE_PORT|PLANE_BIND_ADDRESS|APP_URL)=/' "$destination/native.env" > "$tmp"
    awk '/^(COMPOSE_PROJECT_NAME|PLANE_PORT|PLANE_BIND_ADDRESS|APP_URL)=/' "$installation/native.env" >> "$tmp"
    mv "$tmp" "$installation/native.env"
    local_stores
    image=$(setting PLANE_NATIVE_IMAGE)
    docker image inspect "$image" >/dev/null
    while read -r volume; do
        docker volume create --label "com.docker.compose.project=$project" --label "com.docker.compose.volume=$volume" "${project}_$volume" >/dev/null
        docker run --rm -i --pull never --network none --user 0:0 --entrypoint tar \
            -v "${project}_$volume:/data" "$image" -xzf - -C /data < "$destination/$volume.tar.gz"
    done < <(volumes)
    start
}
bundle() {
    new_output
    copy_distribution "$destination"
    awk '/^(PLANE_NATIVE_IMAGE|PLANE_LAYOUT)=/' "$installation/native.env" > "$destination/bundle.env"
    local -a images=()
    while read -r image; do images+=("$image"); done < <(compose config --images | sort -u)
    ((${#images[@]})) || die "No installable images."
    docker image save "${images[@]}" | gzip -1 > "$destination/images.tar.gz"
    (cd "$destination" && digest "${files[@]}" plane-native-chart.tgz v151-migrations.tgz bundle.env images.tar.gz > SHA256SUMS)
}

case "$action" in
    prepare|install|build|restore|start) mkdir -p "$installation" ;;
esac
case "$action" in
    prepare|install|build|restore|start|backup|bundle|stop)
        lock="$installation/.native-operation"
        mkdir "$lock" || die "Another native operation holds $lock, or this installation is missing."
        trap 'rmdir "$lock"' EXIT ;;
esac
if [[ -f "$installation/native.env" ]]; then
    case "$action" in
        install|start|stop|backup|restore|status)
            [[ $(orchestrator) == compose ]] || die "This installation is managed by Swarm. Use its Swarm launcher." ;;
    esac
fi
case "$action" in
    -h|--help|help) usage ;;
    prepare) prepare ;;
    build) prepare; build_image ;;
    install|start)
        prepare
        if [[ $action == install && ${PLANE_OFFLINE:-0} != 1 && $(setting PLANE_NATIVE_IMAGE) == plane-native:local ]] &&
            ! docker image inspect plane-native:local >/dev/null 2>&1; then build_image; fi
        start ;;
    stop|status|backup|bundle)
        [[ -f "$installation/native.env" ]] || die "Native installation configuration is missing."
        case "$action" in stop) compose stop ;; status) compose ps -a ;; backup) backup ;; bundle) bundle ;; esac ;;
    restore) restore ;;
    load)
        [[ -f "$destination/SHA256SUMS" ]] || die "Pass an offline bundle directory."
        (cd "$destination" && digest -c SHA256SUMS)
        gzip -dc "$destination/images.tar.gz" | docker image load ;;
    *) usage >&2; exit 2 ;;
esac
