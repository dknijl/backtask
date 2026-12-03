#!/usr/bin/env bash

if [[ ${1:-} == native ]]; then
    shift
    here=$(cd "$(dirname "$0")" && pwd)
    for native in "${PLANE_NATIVE_DIST:-$here/../../laravel}" "$here/native" "$here/plane-native"; do
        if [[ -x "$native/manage.sh" ]]; then
            export PLANE_LAYOUT=aio
            exec "$native/manage.sh" "$@"
        fi
    done
    echo "Extract plane-native-launcher.tar.gz next to this script or set PLANE_NATIVE_DIST to its plane-native directory." >&2
    exit 1
fi
set -euo pipefail
umask 077

distribution=$(cd "$(dirname "$0")" && pwd)
file=${PLANE_AIO_ENV_FILE:-$PWD/plane.env}
export PLANE_AIO_ENV_FILE="$(cd "$(dirname "$file")" && pwd)/$(basename "$file")"
file=$PLANE_AIO_ENV_FILE

setting() {
    awk -v k="$1" 'index($0, k "=")==1 { print substr($0, length(k)+2); exit }' "$file"
}

prepare() (
    local tmp
    tmp=$(mktemp "${file}.XXXXXX")
    trap 'rm -f "$tmp"' EXIT
    if [ ! -f "$file" ]; then
        local django live app bridge
        django=$(openssl rand -hex 32)
        live=$(openssl rand -hex 32)
        app=$(openssl rand -base64 32)
        bridge=$(openssl rand -hex 32)
        AIO_DJANGO="$django" AIO_LIVE="$live" AIO_APP="$app" AIO_BRIDGE="$bridge" awk '
            /^SECRET_KEY=/ {print "SECRET_KEY=" ENVIRON["AIO_DJANGO"]; next}
            /^LIVE_SERVER_SECRET_KEY=/ {print "LIVE_SERVER_SECRET_KEY=" ENVIRON["AIO_LIVE"]; next}
            /^PLANE_(ADMIN_AUTH_DRIVER|USER_AUTH_DRIVER|AUTH_MAIL_DRIVER|NOTIFICATION_DRIVER)=/ {sub(/=.*/, "=laravel")}
            /^PLANE_AUTH_BRIDGE_TOKEN=/ {print "PLANE_AUTH_BRIDGE_TOKEN=" ENVIRON["AIO_BRIDGE"]; next}
            {print}
            END {print "APP_KEY=base64:" ENVIRON["AIO_APP"]; print "DOMAIN_NAME="; print "APP_PROTOCOL=http"; print "LISTEN_HTTP_PORT=80"; print "LISTEN_HTTPS_PORT=443"}
        ' "$distribution/variables.env" > "$tmp"
        # A simultaneous prepare must never replace keys already saved by another operator.
        if ln "$tmp" "$file" 2>/dev/null; then
            echo "Created $file. Fill in the public domain, database, Redis, RabbitMQ and storage settings before starting."
        elif [ ! -f "$file" ]; then
            return 1
        fi
    elif grep -Eq '^PLANE_(ADMIN_AUTH_DRIVER|USER_AUTH_DRIVER|AUTH_MAIL_DRIVER|NOTIFICATION_DRIVER)=laravel$' "$file" &&
        { [ -z "$(setting APP_KEY)" ] || [ -z "$(setting PLANE_AUTH_BRIDGE_TOKEN)" ]; }; then
        local lock="${file}.prepare-lock" app bridge
        mkdir "$lock" || { echo "Another preparation holds $lock." >&2; return 1; }
        trap 'rm -f "$tmp"; rmdir "$lock"' EXIT
        app=$(setting APP_KEY)
        bridge=$(setting PLANE_AUTH_BRIDGE_TOKEN)
        if [ -z "$app" ]; then app="base64:$(openssl rand -base64 32)"; fi
        if [ -z "$bridge" ]; then bridge=$(openssl rand -hex 32); fi
        AIO_KEY="$app" AIO_TOKEN="$bridge" awk '
            /^APP_KEY=/ {print "APP_KEY=" ENVIRON["AIO_KEY"]; seenKey=1; next}
            /^PLANE_AUTH_BRIDGE_TOKEN=/ {print "PLANE_AUTH_BRIDGE_TOKEN=" ENVIRON["AIO_TOKEN"]; seenToken=1; next}
            {print}
            END {if (!seenKey) print "APP_KEY=" ENVIRON["AIO_KEY"]; if (!seenToken) print "PLANE_AUTH_BRIDGE_TOKEN=" ENVIRON["AIO_TOKEN"]}
        ' "$file" > "$tmp"
        mv "$tmp" "$file"
    fi
)

start() {
    prepare
    local key
    for key in DOMAIN_NAME DATABASE_URL REDIS_URL AMQP_URL AWS_REGION AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY AWS_S3_BUCKET_NAME SECRET_KEY LIVE_SERVER_SECRET_KEY; do
        if [ -z "$(setting "$key")" ]; then
            echo "Set $key in $file before starting Plane." >&2
            return 1
        fi
    done
    local admin member mail notifications previous_scheduler=
    admin=${PLANE_ADMIN_AUTH_DRIVER:-$(setting PLANE_ADMIN_AUTH_DRIVER)}
    member=${PLANE_USER_AUTH_DRIVER:-$(setting PLANE_USER_AUTH_DRIVER)}
    mail=${PLANE_AUTH_MAIL_DRIVER:-$(setting PLANE_AUTH_MAIL_DRIVER)}
    notifications=${PLANE_NOTIFICATION_DRIVER:-$(setting PLANE_NOTIFICATION_DRIVER)}
    if [[ $admin == laravel || $member == laravel || $mail == laravel || $notifications == laravel ]]; then
        if [[ -z "${APP_KEY:-$(setting APP_KEY)}" || -z "${PLANE_AUTH_BRIDGE_TOKEN:-$(setting PLANE_AUTH_BRIDGE_TOKEN)}" ]]; then
            echo "Set persistent APP_KEY and PLANE_AUTH_BRIDGE_TOKEN before enabling Laravel on this existing installation." >&2
            return 1
        fi
        "${compose[@]}" run --rm --no-deps laravel-migrator
        "${compose[@]}" up -d --wait --wait-timeout 180 laravel
        if [[ $mail == laravel || $notifications == laravel ]]; then
            "${compose[@]}" up -d laravel-auth-worker
        fi
    fi
    if [[ $notifications != laravel ]]; then
        # Include stopped schedulers so retrying an interrupted handoff finishes the outbox drain.
        previous_scheduler=$("${compose[@]}" --profile laravel-mail ps -a -q laravel-scheduler)
        if [[ -n $previous_scheduler ]]; then
            "${compose[@]}" --profile laravel-mail stop laravel-scheduler
        fi
    fi
    "${compose[@]}" up -d plane-aio
    if [[ $mail == laravel || $notifications == laravel ]]; then
        # Celery Beat now has the new driver. Only now start the corresponding Laravel schedule.
        "${compose[@]}" up -d laravel-scheduler
    elif [[ -n $previous_scheduler ]]; then
        # The old AIO producers have stopped. Publish their last committed receipts and let
        # the existing worker finish its queued, delayed or reserved deliveries.
        "${compose[@]}" up -d --no-deps --no-recreate laravel-auth-worker
        "${compose[@]}" --profile laravel-mail exec -T laravel-auth-worker php artisan plane:publish-membership-mail
        "${compose[@]}" --profile laravel-mail exec -T laravel-auth-worker php artisan plane:publish-account-notices
        "${compose[@]}" --profile laravel-mail rm -f laravel-scheduler
    fi
}

compose=(docker compose)
if [[ ${1:-start} != prepare ]] && ! docker compose version >/dev/null 2>&1 && command -v docker-compose >/dev/null; then
    compose=(docker-compose)
fi
compose+=(--project-directory "$(dirname "$file")" --env-file "$file" -f "$distribution/compose.yml")
case "${1:-start}" in
    prepare) prepare ;;
    start) start ;;
    status) "${compose[@]}" --profile '*' ps -a ;;
    stop) "${compose[@]}" --profile '*' stop ;;
    *) echo 'Usage: launch.sh [prepare|start|status|stop]' >&2; exit 2 ;;
esac
