#!/usr/bin/env sh
set -eu
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../.." && pwd)
cd "$root"
if command -v flock >/dev/null 2>&1; then
    exec 9<"$here/start.sh"
    flock -x 9
fi

die() { echo "$*" >&2; exit 1; }
case "$#:${1:-}" in
    0:) worker_only=false ;;
    1:--worker-only) worker_only=true ;;
    2:--php-user)
        worker_only=false
        php_user=${2%%:*}
        PLANE_PREVIEW_UID=$(id -u "$php_user")
        case "$2" in
            *:*) PLANE_PREVIEW_GID=$(python3 -c 'import grp,sys; print(grp.getgrnam(sys.argv[1]).gr_gid)' "${2#*:}") ;;
            *) PLANE_PREVIEW_GID=$(id -g "$php_user") ;;
        esac ;;
    *) die "Usage: $0 [--php-user USER[:GROUP] | --worker-only]" ;;
esac

caller=$(id -u)
deploy_uid=$caller
if [ "$caller" = 0 ]; then
    deploy_uid=${SUDO_UID:-$(python3 -c 'import os; print(os.stat(".").st_uid)')}
fi
: "${PLANE_PREVIEW_UID:=$deploy_uid}"
: "${PLANE_PREVIEW_GID:=$(id -g "$PLANE_PREVIEW_UID")}"
if [ "$PLANE_PREVIEW_UID" = 0 ]; then
    die "Set PLANE_PREVIEW_UID and PLANE_PREVIEW_GID to the non-root PHP worker IDs."
fi
if [ "$deploy_uid" = 0 ]; then deploy_uid=$PLANE_PREVIEW_UID; fi

as_deployer() {
    if [ "$deploy_uid" = "$caller" ]; then "$@"; else sudo -H -u "#$deploy_uid" -- "$@"; fi
}
as_php() {
    if [ "$caller" = 0 ]; then
        sudo -H -u "#$PLANE_PREVIEW_UID" -g "#$PLANE_PREVIEW_GID" -- "$@"
    elif [ "$PLANE_PREVIEW_UID" = "$caller" ]; then "$@"
    else die "Use sudo to configure a different PHP user."; fi
}
laravel_config() {
    as_deployer php -r '
        require "vendor/autoload.php";
        $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo $argv[1] === "cached" ? (int) $app->configurationIsCached() : config($argv[1]);
    ' "$1"
}

parent="$root/storage/framework/plane"
if ! "$worker_only"; then
    [ -r vendor/autoload.php ] || die "Run composer install first, or use --worker-only for containerized Laravel."
    if [ -z "${ONLYOFFICE_PREVIEW_SPOOL:-}" ]; then ONLYOFFICE_PREVIEW_SPOOL=$(laravel_config preview.spool); fi
fi
: "${ONLYOFFICE_PREVIEW_SPOOL:=$parent/onlyoffice}"
export ONLYOFFICE_PREVIEW_SPOOL PLANE_PREVIEW_UID PLANE_PREVIEW_GID

if [ "$ONLYOFFICE_PREVIEW_SPOOL" = "$parent/onlyoffice" ]; then
    if [ ! -d "$parent" ]; then as_deployer sh -c 'umask 077; mkdir -p "$1"' sh "$parent"; fi
    if ! "$worker_only" && ! as_php test -x "$parent"; then
        [ "$caller" = 0 ] || die "PHP cannot traverse $parent; rerun with sudo."
        command -v setfacl >/dev/null || die "Install acl (setfacl) to grant PHP traversal of $parent."
        setfacl -m "u:$PLANE_PREVIEW_UID:--x" "$parent"
    fi
fi
python3 -IB "$here/prepare_spool.py"
if ! "$worker_only"; then
    as_php test -w "$ONLYOFFICE_PREVIEW_SPOOL" && as_php test -x "$ONLYOFFICE_PREVIEW_SPOOL" ||
        die "PHP cannot access $ONLYOFFICE_PREVIEW_SPOOL; check its parent directories."
fi

if docker compose version >/dev/null 2>&1; then
    compose() { docker compose -f "$here/compose.yml" "$@"; }
else
    compose() { docker-compose -f "$here/compose.yml" "$@"; }
fi
echo "ONLYOFFICE spool: $ONLYOFFICE_PREVIEW_SPOOL (PHP UID:GID $PLANE_PREVIEW_UID:$PLANE_PREVIEW_GID)"
set -- up -d --build --wait
container=$(compose ps -aq onlyoffice)
if [ -n "$container" ]; then
    state=$(docker inspect --format '{{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{end}}' "$container")
    case "$state" in restarting*|*" unhealthy") set -- "$@" --force-recreate ;; esac
fi
if ! compose "$@"; then
    compose ps -a >&2
    compose logs --tail 20 onlyoffice >&2
    exit 1
fi
if "$worker_only"; then exit 0; fi

python=${PLANE_MARKITDOWN_PYTHON:-$(laravel_config plane.markitdown_python)}
python=${python:-$root/.venv/bin/python}
as_deployer sh "$here/setup-markitdown.sh" "$python"
if ! as_php "$python" -IB "$here/check_markitdown.py"; then
    if [ "$caller" = 0 ] && [ "$python" = "$root/.venv/bin/python" ] && [ "$PLANE_PREVIEW_UID" != "$deploy_uid" ]; then
        setfacl -R -P -m "u:$PLANE_PREVIEW_UID:rX" "$root/.venv"
        as_php "$python" -IB "$here/check_markitdown.py"
    else
        die "PHP user $PLANE_PREVIEW_UID cannot load MarkItDown using $python."
    fi
fi
if [ "$(laravel_config cached)" = 1 ] && [ "$(laravel_config plane.markitdown_python)" != "$python" ]; then
    as_deployer php artisan config:cache
fi
[ "$(laravel_config plane.markitdown_python)" = "$python" ] ||
    die "Set PLANE_MARKITDOWN_PYTHON=$python in Laravel's environment and refresh its config cache."
as_php php "$here/check_documents.php"
echo "ONLYOFFICE DOCX conversion check passed. Attachment text search uses the Laravel domain queue. If you changed the MarkItDown configuration, restart any existing queue workers that process domain."
