#!/bin/sh
set -eu

# Compose omits the profiled dependency on legacy installs. If the service is
# selected but its migration failed, an optional dependency alone permits startup.
for driver in "${PLANE_ADMIN_AUTH_DRIVER:-}" "${PLANE_USER_AUTH_DRIVER:-}" "${PLANE_AUTH_MAIL_DRIVER:-}" "${PLANE_NOTIFICATION_DRIVER:-}"; do
    if [ "$driver" = laravel ]; then
        authority=${PLANE_LARAVEL_URL:-http://laravel:8080}
        echo "Waiting for Laravel before opening the source proxy." >&2
        until [ "$(wget -q -T 2 -O - "${authority%/}/internal/health")" = ok ]; do
            sleep 2
        done
        break
    fi
done

exec "$@"
