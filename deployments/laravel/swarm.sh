#!/usr/bin/env bash
set -euo pipefail
umask 077
dist=$(cd "$(dirname "$0")" && pwd)
if [[ -f "$dist/native.env" ]]; then default_installation=$dist; else default_installation=$PWD/plane-native-swarm; fi
installation=${PLANE_INSTALL_DIR:-$default_installation}
export PLANE_INSTALL_DIR=$installation
action=${1:-help}
die() { echo "$*" >&2; exit 1; }
if [[ $action == help || $action == --help ]]; then
    echo "swarm.sh native prepare|install|start|stop|status"
    echo "Use a Swarm manager. PLANE_INSTALL_DIR identifies this installation. Port publishing uses Swarm host mode."
    exit 0
fi
case "$action" in
    prepare|start|install) PLANE_ORCHESTRATOR=swarm PLANE_LAYOUT=postgres "$dist/manage.sh" prepare ;;
    status|stop) [[ -f "$installation/native.env" ]] || die "Unknown installation." ;;
    *) die "Unknown native Swarm action." ;;
esac
# Source no shell code from the installation. Pass literal Compose values to the engine.
while IFS='=' read -r key value; do
    [[ $key =~ ^[A-Z][A-Z0-9_]*$ ]] && export "$key=$value"
done < "$installation/native.env"
[[ ${PLANE_ORCHESTRATOR:-} == swarm || ( -z ${PLANE_ORCHESTRATOR:-} && -f "$installation/state-node" ) ]] || die "Use a separate installation directory for Swarm."
[[ $PLANE_LAYOUT == postgres ]] || die "Use a fresh PostgreSQL installation for native Swarm."
[[ $(docker info --format '{{.Swarm.ControlAvailable}}') == true ]] || die "Select a Swarm manager."
stack=$COMPOSE_PROJECT_NAME
# Local PG and object volumes belong to a specific node. Persist that node across upgrades.
node_file=$installation/state-node
if [[ ! -f "$node_file" ]]; then docker info --format '{{.Swarm.NodeID}}' > "$node_file"; fi
read -r PLANE_STATE_NODE < "$node_file"; export PLANE_STATE_NODE
[[ -n $PLANE_STATE_NODE ]] || die "The storage node is missing."
[[ $(docker info --format '{{.Swarm.NodeID}}') == "$PLANE_STATE_NODE" ]] || die "Run the migration on the installation's storage manager."
[[ $action != prepare ]] || exit 0
if [[ $action == status ]]; then docker stack services "$stack"; exit; fi
lock="$installation/.native-operation"
mkdir "$lock" || die "Another operation holds $lock."
trap 'rmdir "$lock"' EXIT
# Swarm configs are immutable, so replace changed content by referencing a new config name.
config="${stack}-ingress-$(cksum < "$dist/Caddyfile" | awk '{print $1}')"
export PLANE_INGRESS_CONFIG=$config
if ! docker config inspect "$config" >/dev/null 2>&1; then docker config create "$config" "$dist/Caddyfile" >/dev/null; fi
install_secret() {
    local key=$1 value=$2 state="$installation/swarm-secret-$1" hash previous="" name=""
    hash=$(printf '%s' "$value" | openssl dgst -sha256 | awk '{print $NF}')
    if [[ -r "$state" ]]; then read -r previous name < "$state"; fi
    if [[ $previous != "$hash" ]] || ! docker secret inspect "$name" >/dev/null 2>&1; then
        name="${stack}-${key}-$(openssl rand -hex 5)"
        printf '%s\n' "$value" | docker secret create "$name" - >/dev/null
        printf '%s %s\n' "$hash" "$name" > "$state.tmp"
        mv "$state.tmp" "$state"
    fi
    export "PLANE_SWARM_$key=$name"
}
install_secret APP_KEY "$APP_KEY"
install_secret DB_PASSWORD "$DB_PASSWORD"
install_secret SECRET_KEY "${SECRET_KEY:-}"
install_secret SMTP_PASSWORD "${EMAIL_HOST_PASSWORD:-}"
deploy() {
    PLANE_ACTIVE_ROLES=$1 PLANE_DB_REPLICAS=$2 docker stack deploy --detach=true --resolve-image never -c "$dist/swarm.yml" "$stack"
}
wait_for_roles() {
    local desired=$1 i roles
    for ((i=0;i<120;i++)); do
        roles=$(docker stack services --format '{{.Name}} {{.Replicas}}' "$stack")
        if awk -v target="$desired/$desired" '$1 !~ /_db$/ && $2 != target {exit 1}' <<< "$roles"; then return; fi
        sleep 1
    done
    die "Service convergence timed out. Inspect docker stack ps $stack."
}
deploy 0 1
wait_for_roles 0
if [[ $action == stop ]]; then deploy 0 0; exit; fi
network="${stack}_default"
docker run --rm --pull never --network "$network" --entrypoint sh postgres:15.7-alpine \
    -ec 'for i in $(seq 1 90); do if pg_isready -q -h db; then exit 0; fi; sleep 1; done; exit 1'
# Use a one-shot Swarm task so its credentials are mounted exactly as in the long-lived services.
migration="${stack}_migration"
if docker service inspect "$migration" >/dev/null 2>&1; then
    task=$(docker service ps -q --no-trunc "$migration" | head -n 1)
    state=$(docker inspect --format '{{.Status.State}}' "$task")
    case "$state" in complete|failed|rejected|shutdown) docker service rm "$migration" >/dev/null ;; *) die "Migration $migration is still active." ;; esac
fi
docker service create --detach=true --no-resolve-image --name "$migration" --mode replicated-job --replicas 1 \
    --restart-condition none --network "$network" --constraint "node.id==$PLANE_STATE_NODE" \
    --secret "source=$PLANE_SWARM_APP_KEY,target=app_key" --secret "source=$PLANE_SWARM_DB_PASSWORD,target=db_password" \
    --secret "source=$PLANE_SWARM_SECRET_KEY,target=secret_key" \
    --env APP_ENV=production --env "APP_URL=$APP_URL" --env APP_KEY_FILE=/run/secrets/app_key --env SECRET_KEY_FILE=/run/secrets/secret_key \
    --env DB_CONNECTION=pgsql --env DB_HOST=db --env "DB_USERNAME=${DB_USERNAME:-plane}" --env "DB_DATABASE=${DB_DATABASE:-plane}" \
    --env DB_PASSWORD_FILE=/run/secrets/db_password "$PLANE_NATIVE_IMAGE" php artisan migrate --seed --force >/dev/null
state=""
for ((i=0;i<180;i++)); do
    task=$(docker service ps -q --no-trunc "$migration" | head -n 1)
    if [[ -n "$task" ]]; then
        state=$(docker inspect --format '{{.Status.State}}' "$task")
        case "$state" in complete) break ;; failed|rejected|shutdown) die "Migration failed. Inspect docker service logs $migration." ;; esac
    fi
    sleep 1
done
[[ $state == complete ]] || die "Migration timed out. Inspect docker service ps $migration."
deploy 1 1
wait_for_roles 1
docker run --rm --pull never --network "$network" --entrypoint php "$PLANE_NATIVE_IMAGE" -r \
    'for ($i=0;$i<60;$i++) { if ((json_decode(@file_get_contents("http://ingress:8080/health"),true)["status"]??null)==="OK")exit; sleep(1); } exit(1);'
