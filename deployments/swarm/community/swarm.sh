#!/usr/bin/env bash

if [[ ${1:-} == native ]]; then
    shift
    here=$(cd "$(dirname "$0")" && pwd)
    for native in "${PLANE_NATIVE_DIST:-$here/../../laravel}" "$here/native" "$here/plane-native"; do
        if [[ -x "$native/swarm.sh" ]]; then
            exec "$native/swarm.sh" "$@"
        fi
    done
    echo "Extract plane-native-launcher.tar.gz next to this script or set PLANE_NATIVE_DIST to its plane-native directory." >&2
    exit 1
fi

BRANCH=${BRANCH:-master}
SERVICE_FOLDER=plane-app
SCRIPT_DIR=$PWD
PLANE_INSTALL_DIR=$PWD/$SERVICE_FOLDER
export APP_RELEASE="stable"
export DOCKERHUB_USER=makeplane

export GH_REPO=makeplane/plane
export RELEASE_DOWNLOAD_URL="https://github.com/$GH_REPO/releases/download"
export FALLBACK_DOWNLOAD_URL="https://raw.githubusercontent.com/$GH_REPO/$BRANCH/deployments/cli/community"

OS_NAME=$(uname)

# Create necessary directories
mkdir -p $PLANE_INSTALL_DIR/archive

DOCKER_FILE_PATH=$PLANE_INSTALL_DIR/docker-compose.yml
DOCKER_ENV_PATH=$PLANE_INSTALL_DIR/plane.env

function print_header() {
clear

cat <<"EOF"
--------------------------------------------
 ____  _                          ///////// 
|  _ \| | __ _ _ __   ___         ///////// 
| |_) | |/ _` | '_ \ / _ \   /////    ///// 
|  __/| | (_| | | | |  __/   /////    ///// 
|_|   |_|\__,_|_| |_|\___|        ////      
                                  ////      
--------------------------------------------
Project management tool from the future
--------------------------------------------
EOF
}

function checkLatestRelease(){
    echo "Checking for the latest release..." >&2
    local latest_release=$(curl -s https://api.github.com/repos/$GH_REPO/releases/latest |  grep -o '"tag_name": *"[^"]*"' | sed 's/"tag_name": *"//;s/"//g')
    if [ -z "$latest_release" ]; then
        echo "Failed to check for the latest release. Exiting..." >&2
        exit 1
    fi

    echo $latest_release    
}

# Function to read stack name from env file
function readStackName() {
    if [ -f "$DOCKER_ENV_PATH" ]; then
        local saved_stack_name=$(grep "^STACK_NAME=" "$DOCKER_ENV_PATH" | cut -d'=' -f2)
        if [ -n "$saved_stack_name" ]; then
            stack_name=$saved_stack_name
            return 1
        fi
    fi
    return 0
}

# Function to get stack name (either from env or user input)
function getStackName() {
    read -p "Enter stack name [plane]: " input_stack_name
    if [ -z "$input_stack_name" ]; then
        input_stack_name="plane"
    fi
    stack_name=$input_stack_name
    updateEnvFile "STACK_NAME" "$stack_name" "$DOCKER_ENV_PATH"
    echo "Using stack name: $stack_name"
}

function syncEnvFile(){
    echo "Syncing environment variables..." >&2
    if [ -f "$PLANE_INSTALL_DIR/plane.env.bak" ]; then        
        # READ keys of plane.env and update the values from plane.env.bak
        while IFS= read -r line
        do
            # ignore if the line is empty or starts with #
            if [ -z "$line" ] || [[ $line == \#* ]]; then
                continue
            fi
            key=$(echo "$line" | cut -d'=' -f1)
            value=$(getEnvValue "$key" "$PLANE_INSTALL_DIR/plane.env.bak")
            if [ -n "$value" ]; then
                updateEnvFile "$key" "$value" "$DOCKER_ENV_PATH"
            fi
        done < "$DOCKER_ENV_PATH"

        value=$(getEnvValue "STACK_NAME" "$PLANE_INSTALL_DIR/plane.env.bak")
        if [ -n "$value" ]; then
            updateEnvFile "STACK_NAME" "$value" "$DOCKER_ENV_PATH"
        fi
    fi
    echo "Environment variables synced successfully" >&2
    rm -f $PLANE_INSTALL_DIR/plane.env.bak
}

function generateStorageCredentials(){
    # Only the bundled MinIO takes its root login from plane.env; external S3 settings stay untouched.
    local use_minio=$(getEnvValue "USE_MINIO" "$DOCKER_ENV_PATH")
    local endpoint=$(getEnvValue "AWS_S3_ENDPOINT_URL" "$DOCKER_ENV_PATH")
    if [ "${use_minio:-1}" != "1" ] || [ "${endpoint:-http://plane-minio:9000}" != "http://plane-minio:9000" ]; then
        return 0
    fi

    # Empty values fall back to the access-key/secret-key placeholders in docker-compose.yml.
    # Older templates quoted the values, so quotes are ignored when comparing.
    local access_key=$(getEnvValue "AWS_ACCESS_KEY_ID" "$DOCKER_ENV_PATH")
    local secret_key=$(getEnvValue "AWS_SECRET_ACCESS_KEY" "$DOCKER_ENV_PATH")
    access_key=${access_key//[\"\']/}
    secret_key=${secret_key//[\"\']/}
    # The secret is what protects MinIO, so keep the pair only when the secret is not the template one.
    if [ "${secret_key:-secret-key}" != "secret-key" ]; then
        return 0
    fi

    updateEnvFile "AWS_ACCESS_KEY_ID" "$(LC_ALL=C tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 20)" "$DOCKER_ENV_PATH"
    updateEnvFile "AWS_SECRET_ACCESS_KEY" "$(LC_ALL=C tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 40)" "$DOCKER_ENV_PATH"
    if [ -n "$access_key$secret_key" ]; then
        echo "NOTICE: Default object-storage credentials were rotated; the new AWS_ACCESS_KEY_ID/AWS_SECRET_ACCESS_KEY are in plane.env" >&2
    else
        echo "Generated object-storage credentials (AWS_ACCESS_KEY_ID/AWS_SECRET_ACCESS_KEY) in plane.env" >&2
    fi
}

function getEnvValue() {
    local key=$1
    local file=$2

    if [ -z "$key" ] || [ -z "$file" ]; then
        echo "Invalid arguments supplied"
        exit 1
    fi

    if [ -f "$file" ]; then
        grep -q "^$key=" "$file"
        if [ $? -eq 0 ]; then
            local value
            value=$(grep "^$key=" "$file" | cut -d'=' -f2-)
            echo "$value"
        else
            echo ""
        fi
    fi
}

function updateEnvFile() {
    local key=$1
    local value=$2
    local file=$3

    if [ -z "$key" ] || [ -z "$value" ] || [ -z "$file" ]; then
        echo "Invalid arguments supplied"
        exit 1
    fi

    if [ ! -f "$file" ]; then
        echo "File not found: $file"
        return 1
    fi
    local tmp
    tmp=$(mktemp "${file}.XXXXXX") || return 1
    if ENV_VALUE="$value" awk -v key="$key" '
        index($0, key "=") == 1 {
            if (!set) print key "=" ENVIRON["ENV_VALUE"]
            set = 1
            next
        }
        { print }
        END { if (!set) print key "=" ENVIRON["ENV_VALUE"] }
    ' "$file" > "$tmp" && mv "$tmp" "$file"; then
        return 0
    fi
    rm -f "$tmp"
    return 1
}

function download() {
    local fresh=yes
    [ ! -f "$DOCKER_ENV_PATH" ] || fresh=no
    umask 077
    cd $SCRIPT_DIR || exit 1  
    TS=$(date +%s)
    if [ -f "$PLANE_INSTALL_DIR/docker-compose.yml" ]; then
        mv $PLANE_INSTALL_DIR/docker-compose.yml $PLANE_INSTALL_DIR/archive/$TS.docker-compose.yml
    fi

    echo $RELEASE_DOWNLOAD_URL
    echo $FALLBACK_DOWNLOAD_URL
    echo $APP_RELEASE

    RESPONSE=$(curl -H 'Cache-Control: no-cache, no-store' -s -w "HTTPSTATUS:%{http_code}" "$RELEASE_DOWNLOAD_URL/$APP_RELEASE/docker-compose.yml?$(date +%s)")
    BODY=$(echo "$RESPONSE" | sed -e 's/HTTPSTATUS\:.*//g')
    STATUS=$(echo "$RESPONSE" | tr -d '\n' | sed -e 's/.*HTTPSTATUS://')

    if [ "$STATUS" -eq 200 ]; then
        echo "$BODY" > $PLANE_INSTALL_DIR/docker-compose.yml
    else
        # Fallback to download from the raw github url
        RESPONSE=$(curl -H 'Cache-Control: no-cache, no-store' -s -w "HTTPSTATUS:%{http_code}" "$FALLBACK_DOWNLOAD_URL/docker-compose.yml?$(date +%s)")
        BODY=$(echo "$RESPONSE" | sed -e 's/HTTPSTATUS\:.*//g')
        STATUS=$(echo "$RESPONSE" | tr -d '\n' | sed -e 's/.*HTTPSTATUS://')

        if [ "$STATUS" -eq 200 ]; then
            echo "$BODY" > $PLANE_INSTALL_DIR/docker-compose.yml
        else
            echo "Failed to download docker-compose.yml. HTTP Status: $STATUS"
            echo "URL: $RELEASE_DOWNLOAD_URL/$APP_RELEASE/docker-compose.yml"
            mv $PLANE_INSTALL_DIR/archive/$TS.docker-compose.yml $PLANE_INSTALL_DIR/docker-compose.yml
            exit 1
        fi
    fi

    RESPONSE=$(curl -H 'Cache-Control: no-cache, no-store' -s -w "HTTPSTATUS:%{http_code}" "$RELEASE_DOWNLOAD_URL/$APP_RELEASE/variables.env?$(date +%s)")
    BODY=$(echo "$RESPONSE" | sed -e 's/HTTPSTATUS\:.*//g')
    STATUS=$(echo "$RESPONSE" | tr -d '\n' | sed -e 's/.*HTTPSTATUS://')

    if [ "$STATUS" -eq 200 ]; then
        echo "$BODY" > $PLANE_INSTALL_DIR/variables-upgrade.env
    else
        # Fallback to download from the raw github url
        RESPONSE=$(curl -H 'Cache-Control: no-cache, no-store' -s -w "HTTPSTATUS:%{http_code}" "$FALLBACK_DOWNLOAD_URL/variables.env?$(date +%s)")
        BODY=$(echo "$RESPONSE" | sed -e 's/HTTPSTATUS\:.*//g')
        STATUS=$(echo "$RESPONSE" | tr -d '\n' | sed -e 's/.*HTTPSTATUS://')

        if [ "$STATUS" -eq 200 ]; then
            echo "$BODY" > $PLANE_INSTALL_DIR/variables-upgrade.env
        else
            echo "Failed to download variables.env. HTTP Status: $STATUS"
            echo "URL: $RELEASE_DOWNLOAD_URL/$APP_RELEASE/variables.env"
            mv $PLANE_INSTALL_DIR/archive/$TS.docker-compose.yml $PLANE_INSTALL_DIR/docker-compose.yml
            exit 1
        fi
    fi

    if [ -f "$DOCKER_ENV_PATH" ];
    then
        cp "$DOCKER_ENV_PATH" "$PLANE_INSTALL_DIR/archive/$TS.env"
        cp "$DOCKER_ENV_PATH" "$PLANE_INSTALL_DIR/plane.env.bak"
    fi

    mv $PLANE_INSTALL_DIR/variables-upgrade.env $DOCKER_ENV_PATH

    syncEnvFile
    generateStorageCredentials
    initializeSwarmAuth "$fresh" || return 1

    updateEnvFile "APP_RELEASE" "$APP_RELEASE" "$DOCKER_ENV_PATH"

}
function initializeSwarmAuth() {
    local fresh=$1 key value
    grep -Eq '^  laravel:$' "$DOCKER_FILE_PATH" || return 0
    if [ "$fresh" = yes ]; then
        for key in PLANE_ADMIN_AUTH_DRIVER PLANE_USER_AUTH_DRIVER PLANE_AUTH_MAIL_DRIVER PLANE_NOTIFICATION_DRIVER; do
            updateEnvFile "$key" laravel "$DOCKER_ENV_PATH" || return 1
        done
        for key in LARAVEL_REPLICAS LARAVEL_AUTH_MAIL_WORKER_REPLICAS LARAVEL_SCHEDULER_REPLICAS; do
            updateEnvFile "$key" 1 "$DOCKER_ENV_PATH" || return 1
        done
        for key in SECRET_KEY LIVE_SERVER_SECRET_KEY; do
            value=$(getEnvValue "$key" "$DOCKER_ENV_PATH")
            if [ -z "$value" ] || [ "$value" = change-this-key-on-deployment ]; then
                value=$(openssl rand -hex 32) && updateEnvFile "$key" "$value" "$DOCKER_ENV_PATH" || return 1
            fi
        done
    fi
    if [ -z "$(getEnvValue APP_KEY "$DOCKER_ENV_PATH")" ]; then
        value=$(openssl rand -base64 32) && updateEnvFile APP_KEY "base64:$value" "$DOCKER_ENV_PATH" || return 1
    fi
    if [ -z "$(getEnvValue PLANE_AUTH_BRIDGE_TOKEN "$DOCKER_ENV_PATH")" ]; then
        value=$(openssl rand -hex 32) && updateEnvFile PLANE_AUTH_BRIDGE_TOKEN "$value" "$DOCKER_ENV_PATH" || return 1
    fi
}

# Release env files contain simple KEY=value assignments. Preserve mail senders,
# dollar signs and quoted strings without executing installed configuration as shell.
function loadSwarmEnv() {
    local line key value
    while IFS= read -r line || [ -n "$line" ]; do
        [[ "$line" =~ ^([a-zA-Z_][a-zA-Z0-9_]*)=(.*)$ ]] || continue
        key=${BASH_REMATCH[1]}
        value=${BASH_REMATCH[2]}
        value=${value%$'\r'}
        if [[ "$value" == \"*\" || "$value" == \'*\' ]]; then
            value=${value:1:${#value}-2}
        fi
        case "$key" in
            WEB_URL|CORS_ALLOWED_ORIGINS) value=${value//'${APP_DOMAIN}'/${APP_DOMAIN:-localhost}} ;;
        esac
        export "$key=$value"
    done < "$DOCKER_ENV_PATH"
}

# Select services from the Docker CLI's canonical output. Stack deploy without
# --prune leaves unselected live services untouched. Escape resolved dollar signs
# before Docker performs the second interpolation on this private temporary file.
function stageManifest() {
    local rendered=$1 selected=$2 alias=${3:-}
    awk -v selected=" $selected " -v alias="$alias" '
        /^[^ ]/ {services = ($0 == "services:"); keep = 1; dependency = 0}
        services && /^  [^ ]/ {
            dependency = 0
            name=$0; sub(/^  /,"",name); sub(/:$/,"",name)
            keep = index(selected, " " name " ") != 0
            if (keep && alias != "") $0="  " alias ":"
        }
        services && /^    [^ ]/ {dependency = ($0 == "    depends_on:")}
        keep && !dependency {gsub(/\$/, "$$"); print}
    ' "$rendered"
}

function waitSwarmTask() {
    local service=$1 run=${2:-} deadline=$((SECONDS + ${PLANE_SWARM_TIMEOUT:-300})) id state
    while (( SECONDS < deadline )); do
        for id in $(docker service ps -q --no-trunc "$service"); do
            [ -z "$run" ] || [ "$(docker inspect --type task -f '{{ index .Spec.ContainerSpec.Labels "plane.rollout" }}' "$id")" = "$run" ] || continue
            state=$(docker inspect --type task -f '{{.Status.State}}' "$id") || return 1
            case "$state" in
                complete) return 0 ;;
                failed|rejected|orphaned|shutdown)
                    echo "$service task $id ended in $state. Inspect docker service logs $service." >&2
                    return 1 ;;
            esac
            break
        done
        sleep 1
    done
    echo "Timed out waiting for $service. Check docker service ps $service." >&2
    return 1
}

function waitSwarmService() {
    local service=$1 deadline=$((SECONDS + ${PLANE_SWARM_TIMEOUT:-300})) replicas update
    while (( SECONDS < deadline )); do
        replicas=$(docker service ls --format '{{.Name}} {{.Replicas}}' | awk -v name="$service" '$1==name {print $2}')
        update=$(docker service inspect -f '{{if .UpdateStatus}}{{.UpdateStatus.State}}{{end}}' "$service") || return 1
        case "$update" in
            paused|rollback*) echo "$service update entered $update." >&2; return 1 ;;
            updating) sleep 1; continue ;;
        esac
        if [[ "$replicas" =~ ^([1-9][0-9]*)/([1-9][0-9]*)$ && "${BASH_REMATCH[1]}" == "${BASH_REMATCH[2]}" ]]; then
            return 0
        fi
        sleep 1
    done
    echo "Timed out waiting for $service. Check docker service ps $service." >&2
    return 1
}

function stageSwarmAuth() (
    set -euo pipefail
    umask 077
    local work lock run services key
    work=$(mktemp -d) || exit 1
    lock=""
    trap 'if [ -n "$lock" ]; then docker config rm "$lock" >/dev/null || true; fi; rm -rf "$work"' EXIT
    trap 'exit 130' INT TERM
    # The Swarm manager enforces unique config names across its nodes.
    lock=$(printf 'Laravel rollout\n' | docker config create "${stack_name}_laravel_rollout_lock" -) || {
        echo "Another Laravel rollout holds the stack lock. Check active migration tasks before retrying." >&2
        exit 1
    }
    run=$(openssl rand -hex 12) || exit 1
    services=laravel
    if [[ ${PLANE_AUTH_MAIL_DRIVER:-celery} == laravel || ${PLANE_NOTIFICATION_DRIVER:-legacy} == laravel ]]; then
        services="laravel laravel-auth-worker laravel-scheduler"
        for key in LARAVEL_AUTH_MAIL_WORKER_REPLICAS LARAVEL_SCHEDULER_REPLICAS; do
            [[ ${!key:-} =~ ^[1-9][0-9]*$ ]] || { echo "Set $key to a positive replica count." >&2; exit 1; }
        done
    fi
    [[ ${LARAVEL_REPLICAS:-} =~ ^[1-9][0-9]*$ ]] || { echo "Set LARAVEL_REPLICAS to a positive replica count." >&2; exit 1; }
    docker stack config -c "$DOCKER_FILE_PATH" > "$work/full.yml" || exit 1
    grep -q '^  laravel:$' "$work/full.yml" || { echo "This release lacks the Laravel service." >&2; exit 1; }
    if grep -q '^  plane-db:$' "$work/full.yml"; then
        stageManifest "$work/full.yml" plane-db > "$work/db.yml" || exit 1
        docker stack deploy -c "$work/db.yml" "$stack_name" || exit 1
        waitSwarmService "${stack_name}_plane-db" || exit 1
    fi
    stageManifest "$work/full.yml" laravel laravel-migrator > "$work/migrate.yml" || exit 1
    head -n 1 "$work/full.yml" > "$work/job.yml" || exit 1
    cat >> "$work/job.yml" <<EOF || exit 1
services:
  laravel-migrator:
    command: ["php", "artisan", "migrate", "--force"]
    labels:
      plane.rollout: "$run"
    healthcheck:
      disable: true
    deploy:
      replicas: 1
      restart_policy:
        condition: none
EOF
    docker stack deploy -c "$work/migrate.yml" -c "$work/job.yml" "$stack_name" || exit 1
    waitSwarmTask "${stack_name}_laravel-migrator" "$run" || exit 1
    stageManifest "$work/full.yml" "$services" > "$work/php.yml" || exit 1
    docker stack deploy -c "$work/php.yml" "$stack_name" || exit 1
    for key in $services; do
        waitSwarmService "${stack_name}_$key" || exit 1
    done
    # Only now may public API/proxy services receive the selected authority.
    docker stack deploy -c "$DOCKER_FILE_PATH" "$stack_name" || exit 1
)

function deployStack() {
    if [ ! -f "$DOCKER_FILE_PATH" ] || [ ! -f "$DOCKER_ENV_PATH" ]; then
        APP_RELEASE=$(checkLatestRelease) || return 1
        download || return 1
    fi
    [ -n "$stack_name" ] || getStackName
    loadSwarmEnv || return 1
    echo "Starting ${stack_name} stack..."
    if [[ ${PLANE_ADMIN_AUTH_DRIVER:-django} == laravel || ${PLANE_USER_AUTH_DRIVER:-django} == laravel ||
          ${PLANE_AUTH_MAIL_DRIVER:-celery} == laravel || ${PLANE_NOTIFICATION_DRIVER:-legacy} == laravel ]]; then
        if [ -z "${APP_KEY:-}" ] || [ -z "${PLANE_AUTH_BRIDGE_TOKEN:-}" ]; then
            initializeSwarmAuth no || return 1
            loadSwarmEnv || return 1
        fi
        stageSwarmAuth || return 1
    else
        docker stack deploy -c "$DOCKER_FILE_PATH" "$stack_name" || return 1
    fi
    if docker service inspect "${stack_name}_migrator" --format '{{.ID}}' >/dev/null 2>&1; then
        waitSwarmTask "${stack_name}_migrator" || return 1
    fi
    waitSwarmService "${stack_name}_api" || return 1
    echo "Plane is available at $WEB_URL"
}

function removeStack() {
    if [ -z "$stack_name" ]; then
        echo "Stack name not found"
        exit 1
    fi
    echo "Removing ${stack_name} stack..."
    docker stack rm "$stack_name"
    echo "Waiting for services to be removed..."
    while docker stack ls | grep -q "$stack_name"; do
        sleep 1
    done
    sleep 20
    echo "Services stopped successfully ✅"
}

function viewStatus() {
    echo "Checking status of ${stack_name} stack..."
    if [ -z "$stack_name" ]; then
        echo "Stack name not found"
        exit 1
    fi
    docker stack ps "$stack_name"
}

function redeployStack() {   
    echo "ReDeploying ${stack_name} stack..."
    deployStack
}

function upgrade() {

    echo "Checking status of ${stack_name} stack..."
    if [ -z "$stack_name" ]; then
        echo "Stack name not found"
        exit 1
    fi
    
    local latest_release
    latest_release=$(checkLatestRelease) || exit 1

    echo ""
    echo "Current release: $APP_RELEASE"

    if [ "$latest_release" == "$APP_RELEASE" ]; then
        echo ""
        echo "You are already using the latest release"
        exit 0
    fi

    echo "Latest release: $latest_release"
    echo ""

    # Check for confirmation to upgrade
    echo "Do you want to upgrade to the latest release ($latest_release)?"
    read -p "Continue? [y/N]: " confirm

    if [[ ! "$confirm" =~ ^[Yy]$ ]]; then
        echo "Exiting..."
        exit 0
    fi

    export APP_RELEASE=$latest_release

    # check if stack exists
    echo "Upgrading ${stack_name} stack..."

    # check env file and take backup
    if [ -f "$DOCKER_ENV_PATH" ]; then
        cp "$DOCKER_ENV_PATH" "${DOCKER_ENV_PATH}.bak"
    fi

    download || return 1
    redeployStack
}

function viewSpecificLogs() {
    local service=$1
    
    # Input validation
    if [ -z "$service" ]; then
        echo "Error: Please specify a service name"
        return 1
    fi

    # Main loop for service logs
    while true; do
        # Get all running containers for the service
        local running_containers=$(docker ps --filter "name=${stack_name}_${service}" --filter "status=running" -q)

        # If no running containers found, try service logs
        if [ -z "$running_containers" ]; then
            echo "No running containers found for ${stack_name}_${service}, checking service logs..."
            if docker service inspect ${stack_name}_${service} >/dev/null 2>&1; then
                echo "Press Ctrl+C or 'q' to exit logs"
                docker service logs ${stack_name}_${service} -f
                break
            else
                echo "Error: No running containers or services found for ${stack_name}_${service}"
                return 1
            fi
            return
        fi

        # If multiple containers are running, let user choose
        if [ $(echo "$running_containers" | grep -v '^$' | wc -l) -gt 1 ]; then
            clear
            echo "Multiple containers found for ${stack_name}_${service}:"
            local i=1
            # Use regular arrays instead of associative arrays
            container_ids=()
            container_names=()
            
            while read -r container_id; do
                if [ -n "$container_id" ]; then
                    local container_name=$(docker inspect --format '{{.Name}}' "$container_id" | sed 's/\///')
                    container_ids[$i]=$container_id
                    container_names[$i]=$container_name
                    echo "[$i] ${container_names[$i]} (${container_ids[$i]})"
                    i=$((i+1))
                fi
            done <<< "$running_containers"
            
            echo -e "\nPlease select a container number:"
            read -r selection

            if [[ "$selection" =~ ^[0-9]+$ ]] && [ -n "${container_ids[$selection]}" ]; then
                local selected_container=${container_ids[$selection]}
                clear
                echo "Showing logs for container: ${container_names[$selection]}"
                echo "Press Ctrl+C or 'q' to return to container selection"
                
                # Start watching logs in the background
                docker container logs -f "$selected_container" &
                local log_pid=$!
                
                while true; do
                    read -r -n 1 input
                    if [[ $input == "q" ]]; then
                        kill $log_pid 2>/dev/null
                        wait $log_pid 2>/dev/null
                        break
                    fi
                done
                clear
            else
                echo "Error: Invalid selection"
                sleep 2
            fi
        else
            # Single container case
            local container_name=$(docker inspect --format '{{.Name}}' "$running_containers" | sed 's/\///')
            echo "Showing logs for container: $container_name"
            echo "Press Ctrl+C or 'q' to exit logs"
            docker container logs -f "$running_containers" &
            local log_pid=$!
            
            while true; do
                read -r -n 1 input
                if [[ $input == "q" ]]; then
                    kill $log_pid 2>/dev/null
                    wait $log_pid 2>/dev/null
                    break
                fi
            done
            break
        fi
    done
}

function viewLogs(){
    
    ARG_SERVICE_NAME=$2
    if [ -z "$ARG_SERVICE_NAME" ];
    then
        echo
        echo "Select a Service you want to view the logs for:"
        echo "   1) Web"
        echo "   2) Space"
        echo "   3) API"
        echo "   4) Worker"
        echo "   5) Beat-Worker"
        echo "   6) Migrator"
        echo "   7) Proxy"
        echo "   8) Redis"
        echo "   9) Postgres"
        echo "   10) Minio"
        echo "   11) RabbitMQ"
        echo "   0) Back to Main Menu"
        echo 
        read -p "Service: " DOCKER_SERVICE_NAME 

        until (( DOCKER_SERVICE_NAME >= 0 && DOCKER_SERVICE_NAME <= 11 )); do
            echo "Invalid selection. Please enter a number between 0 and 11."
            read -p "Service: " DOCKER_SERVICE_NAME
        done

        if [ -z "$DOCKER_SERVICE_NAME" ];
        then
            echo "INVALID SERVICE NAME SUPPLIED"
        else
            case $DOCKER_SERVICE_NAME in
                1) viewSpecificLogs "web";;
                2) viewSpecificLogs "space";;
                3) viewSpecificLogs "api";;
                4) viewSpecificLogs "worker";;
                5) viewSpecificLogs "beat-worker";;
                6) viewSpecificLogs "migrator";;
                7) viewSpecificLogs "proxy";;
                8) viewSpecificLogs "plane-redis";;
                9) viewSpecificLogs "plane-db";;
                10) viewSpecificLogs "plane-minio";;
                11) viewSpecificLogs "plane-mq";;
                0) askForAction;;
                *) echo "INVALID SERVICE NAME SUPPLIED";;
            esac
        fi
    elif [ -n "$ARG_SERVICE_NAME" ];
    then
        ARG_SERVICE_NAME=$(echo "$ARG_SERVICE_NAME" | tr '[:upper:]' '[:lower:]')
        case $ARG_SERVICE_NAME in
            web) viewSpecificLogs "web";;
            space) viewSpecificLogs "space";;
            api) viewSpecificLogs "api";;
            worker) viewSpecificLogs "worker";;
            beat-worker) viewSpecificLogs "beat-worker";;
            migrator) viewSpecificLogs "migrator";;
            proxy) viewSpecificLogs "proxy";;
            redis) viewSpecificLogs "plane-redis";;
            postgres) viewSpecificLogs "plane-db";;
            minio) viewSpecificLogs "plane-minio";;
            rabbitmq) viewSpecificLogs "plane-mq";;
            *) echo "INVALID SERVICE NAME SUPPLIED";;
        esac
    else
        echo "INVALID SERVICE NAME SUPPLIED"
    fi
}



function askForAction() {
    # Rest of askForAction remains the same but use $stack_name instead of $STACK_NAME
    local DEFAULT_ACTION=$1

    if [ -z "$DEFAULT_ACTION" ]; then
        echo
        echo "Select an Action you want to perform:"
        echo "   1) Deploy Stack"
        echo "   2) Remove Stack"
        echo "   3) View Stack Status"
        echo "   4) Redeploy Stack"
        echo "   5) Upgrade"
        echo "   6) View Logs"
        echo "   7) Exit"
        echo 
        read -p "Action [3]: " ACTION
        until [[ -z "$ACTION" || "$ACTION" =~ ^[1-7]$ ]]; do
            echo "$ACTION: invalid selection."
            read -p "Action [3]: " ACTION
        done

        if [ -z "$ACTION" ]; then
            ACTION=3
        fi
        echo
    fi

    if [ "$ACTION" == "1" ] || [ "$DEFAULT_ACTION" == "deploy" ]; then
        deployStack
    elif [ "$ACTION" == "2" ] || [ "$DEFAULT_ACTION" == "remove" ]; then
        removeStack
    elif [ "$ACTION" == "3" ] || [ "$DEFAULT_ACTION" == "status" ]; then
        viewStatus
    elif [ "$ACTION" == "4" ] || [ "$DEFAULT_ACTION" == "redeploy" ]; then
        redeployStack
    elif [ "$ACTION" == "5" ] || [ "$DEFAULT_ACTION" == "upgrade" ]; then
        upgrade
    elif [ "$ACTION" == "6" ] || [ "$DEFAULT_ACTION" == "logs" ]; then
        viewLogs "$@"
    elif [ "$ACTION" == "7" ] || [ "$DEFAULT_ACTION" == "exit" ]; then
        exit 0
    else
        echo "INVALID ACTION SUPPLIED"
    fi
}

if [[ "${BASH_SOURCE[0]}" != "$0" ]]; then
    return 0
fi

# Initialize stack name at script start

if [ -z "$stack_name" ]; then
    readStackName
fi

# Sync environment variables
if [ -f "$DOCKER_ENV_PATH" ]; then
    DOCKERHUB_USER=$(getEnvValue "DOCKERHUB_USER" "$DOCKER_ENV_PATH")
    APP_RELEASE=$(getEnvValue "APP_RELEASE" "$DOCKER_ENV_PATH")

    if [ -z "$DOCKERHUB_USER" ]; then
        DOCKERHUB_USER=makeplane
        updateEnvFile "DOCKERHUB_USER" "$DOCKERHUB_USER" "$DOCKER_ENV_PATH"
    fi

    if [ -z "$APP_RELEASE" ]; then
        APP_RELEASE=stable
        updateEnvFile "APP_RELEASE" "$APP_RELEASE" "$DOCKER_ENV_PATH"
    fi
fi


# Main execution
print_header
askForAction "$@"
