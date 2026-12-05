#!/usr/bin/env sh
set -eu
repo=$(cd "$(dirname "$0")/../.." && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cat > "$tmp/docker" <<'DOCKER'
#!/usr/bin/env sh
case "$*" in
    'compose version') exit 0 ;;
    *' ps -aq onlyoffice') echo previous-worker ;;
    'inspect '*) echo 'restarting unhealthy' ;;
    *' up -d --build --wait --force-recreate') echo "$PLANE_PREVIEW_UID:$PLANE_PREVIEW_GID" > "$RESULT" ;;
    *) exit 1 ;;
esac
DOCKER
chmod +x "$tmp/docker"
export PATH="$tmp:$PATH" RESULT="$tmp/result" ONLYOFFICE_PREVIEW_SPOOL="$tmp/private spool"
mkdir "$ONLYOFFICE_PREVIEW_SPOOL"
chmod 755 "$ONLYOFFICE_PREVIEW_SPOOL"
if [ "$(id -u)" = 0 ]; then
    # Reproduce a previous sudo launch that left its heartbeat owned by root.
    : "${SUDO_UID:=$(id -u nobody)}"
    export SUDO_UID
    touch "$ONLYOFFICE_PREVIEW_SPOOL/.heartbeat"
    expected=$SUDO_UID
else
    expected=$(id -u)
fi
"$repo/deployments/onlyoffice/start.sh" --worker-only
test "$(cat "$RESULT")" = "$expected:$(id -g "$expected")"
test ! -e "$ONLYOFFICE_PREVIEW_SPOOL/.heartbeat"
python3 -c 'import os,stat,sys; s=os.stat(os.environ["ONLYOFFICE_PREVIEW_SPOOL"]); assert s.st_uid == int(sys.argv[1]) and stat.S_IMODE(s.st_mode) == 0o700' "$expected"
# A typo must not change ownership or permissions on an unrelated directory.
export ONLYOFFICE_PREVIEW_SPOOL="$tmp"
if "$repo/deployments/onlyoffice/start.sh" --worker-only; then exit 1; fi
