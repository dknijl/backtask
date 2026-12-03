#!/usr/bin/env bash
set -euo pipefail
export COPYFILE_DISABLE=1
tag=${1:?Pass a release tag}
archive=${2:?Pass a path for the launcher archive}
[[ $tag =~ ^[[:alnum:]_][[:alnum:]._-]*$ ]]
dist=$(cd "$(dirname "$0")" && pwd)
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
mkdir "$stage/plane-native"
source "$dist/distribution.sh"
copy_distribution "$stage/plane-native"
printf 'PLANE_LAYOUT=postgres\nPLANE_NATIVE_IMAGE=makeplane/plane-native:%s\n' "$tag" > "$stage/plane-native/bundle.env"
cp "$dist/../../setup.sh" "$stage/setup.sh"
tar -czf "$archive" -C "$stage" setup.sh plane-native
