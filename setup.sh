#!/usr/bin/env bash

# Plane Project Setup Script
# This script prepares the local development environment by setting up all necessary .env files
# https://github.com/makeplane/plane

# Set colors for output messages
GREEN='\033[0;32m'
BLUE='\033[0;34m'
YELLOW='\033[1;33m'
RED='\033[0;31m'
BOLD='\033[1m'
NC='\033[0m' # No Color

# Print header
echo -e "${BOLD}${BLUE}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${NC}"
echo -e "${BOLD}${BLUE}                   Plane - Project Management Tool                    ${NC}"
echo -e "${BOLD}${BLUE}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${NC}"
echo -e "${BOLD}Setting up your development environment...${NC}\n"

# Function to handle file copying with error checking
copy_env_file() {
    local source=$1
    local destination=$2

    if [ ! -f "$source" ]; then
        echo -e "${RED}Error: Source file $source does not exist.${NC}"
        return 1
    fi

    if [ -e "$destination" ]; then
        echo "Keeping $destination"
        return 0
    fi

    cp "$source" "$destination"

    if [ $? -eq 0 ]; then
        echo -e "${GREEN}✓${NC} Copied $destination"
    else
        echo -e "${RED}✗${NC} Failed to copy $destination"
        return 1
    fi
}

# Export character encoding settings for macOS compatibility
export LC_ALL=C
export LC_CTYPE=C
echo -e "${YELLOW}Setting up environment files...${NC}"

# Copy all environment example files
services=("" "web" "api" "space" "admin" "live")
success=true
restore_root_env=false
if [ ! -e ./.env ] && [ -e ./apps/api/.env ]; then
    restore_root_env=true
fi

for service in "${services[@]}"; do
    if [ "$service" == "" ]; then
        # Handle root .env file
        prefix="./"
    else
        # Handle service .env files in apps folder
        prefix="./apps/$service/"
    fi

    copy_env_file "${prefix}.env.example" "${prefix}.env" || success=false
done

# Read the assignment verbatim. Tokens and base64 keys can include equals signs.
env_value() {
    awk -v key="$2" 'index($0, key "=") == 1 { value = substr($0, length(key) + 2) } END { print value }' "$1"
}

write_env_value() {
    local file=$1 key=$2 value=$3 tmp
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

initialize_credentials() {
    local value key other placeholder
    value=$(env_value ./apps/api/.env SECRET_KEY)
    if [ -z "$value" ]; then
        value=$(openssl rand -hex 32) || return 1
        write_env_value ./apps/api/.env SECRET_KEY "$value" || return 1
    fi
    # The auth-mail worker reads SMTP credentials encrypted with Django's key.
    if [ -z "$(env_value ./.env SECRET_KEY)" ]; then
        write_env_value ./.env SECRET_KEY "$value" || return 1
    fi
    if [ -z "$(env_value ./.env APP_KEY)" ]; then
        value=$(openssl rand -base64 32) || return 1
        write_env_value ./.env APP_KEY "base64:$value" || return 1
    fi
    if [ -z "$(env_value ./.env PLANE_AUTH_BRIDGE_TOKEN)" ]; then
        value=$(openssl rand -hex 32) || return 1
        write_env_value ./.env PLANE_AUTH_BRIDGE_TOKEN "$value" || return 1
    fi

    # Recover either missing copy from the existing installation. Explicit
    # credentials for external storage remain under the operator's control.
    for key in AWS_ACCESS_KEY_ID AWS_SECRET_ACCESS_KEY; do
        value=$(env_value ./.env "$key")
        other=$(env_value ./apps/api/.env "$key")
        if [ "$key" = AWS_ACCESS_KEY_ID ]; then placeholder=access-key; else placeholder=secret-key; fi
        if [ -z "$value" ] || [ "$value" = "$placeholder" ] || [ "$value" = "\"$placeholder\"" ]; then
            value=$other
            if [ -z "$value" ] || [ "$value" = "$placeholder" ] || [ "$value" = "\"$placeholder\"" ]; then
                value=$(openssl rand -hex 20) || return 1
            fi
            write_env_value ./.env "$key" "$value" || return 1
        fi
        if [ -z "$other" ] || [ "$other" = "$placeholder" ] || [ "$other" = "\"$placeholder\"" ]; then
            write_env_value ./apps/api/.env "$key" "$value" || return 1
        fi
    done
}

if [ "$success" = true ]; then
    if [ "$restore_root_env" = true ]; then
        # An API configuration already exists. Recovering its root file must not initiate a cutover.
        write_env_value ./.env COMPOSE_PROFILES "" &&
            write_env_value ./.env PLANE_ADMIN_AUTH_DRIVER django &&
            write_env_value ./.env PLANE_USER_AUTH_DRIVER django &&
            write_env_value ./.env PLANE_AUTH_MAIL_DRIVER celery &&
            write_env_value ./.env PLANE_NOTIFICATION_DRIVER legacy || success=false
    fi
    initialize_credentials || success=false
    if [ -z "$(env_value ./.env EMAIL_LOG_RETENTION_DAYS)" ]; then
        previous_retention=$(env_value ./apps/api/.env EMAIL_LOG_RETENTION_DAYS)
        if [ -n "$previous_retention" ]; then
            write_env_value ./.env EMAIL_LOG_RETENTION_DAYS "$previous_retention" || success=false
        fi
    fi
fi

# Activate pnpm (version set in package.json)
corepack enable pnpm || success=false
# Install Node dependencies
pnpm install || success=false

# Summary
echo -e "\n${YELLOW}Setup status:${NC}"
if [ "$success" = true ]; then
    echo -e "${GREEN}✓${NC} Environment setup completed successfully!\n"
    echo -e "${BOLD}Next steps:${NC}"
    echo -e "1. Review the .env files in each folder if needed"
    echo -e "2. Start the services with: ${BOLD}docker compose -f docker-compose-local.yml up -d${NC}"
    echo -e "\n${GREEN}Happy coding! 🚀${NC}"
else
    echo -e "${RED}✗${NC} Some issues occurred during setup. Please check the errors above.\n"
    echo -e "For help, visit: ${BLUE}https://github.com/makeplane/plane${NC}"
    exit 1
fi
