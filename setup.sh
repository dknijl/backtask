#!/usr/bin/env bash
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
# Older native release instructions included the selector.
if [[ ${1:-} == native ]]; then shift; fi
if [[ $# == 0 ]]; then set -- prepare; fi
if [[ -x "$here/deployments/laravel/manage.sh" ]]; then
    exec "$here/deployments/laravel/manage.sh" "$@"
fi
if [[ -f "$here/plane-native/bundle.env" && -x "$here/plane-native/manage.sh" ]]; then
    export PLANE_INSTALL_DIR=${PLANE_INSTALL_DIR:-"$PWD/plane-native-install"}
    exec "$here/plane-native/manage.sh" "$@"
fi
echo "Extract the complete plane-native-launcher.tar.gz before running setup.sh." >&2
exit 1
