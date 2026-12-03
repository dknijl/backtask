#!/usr/bin/env bash
set -euo pipefail
export COPYFILE_DISABLE=1
release=${1:?Pass the matching AIO and Laravel release tag}
archive=${2:?Pass an output archive path}
[[ $release =~ ^[[:alnum:]_][[:alnum:]._-]*$ ]]
source_dir=$(cd "$(dirname "$0")" && pwd)
stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
mkdir "$stage/plane-aio"
cp "$source_dir"/{launch.sh,compose.yml,README.md} "$stage/plane-aio/"
sed "s/^APP_RELEASE=.*/APP_RELEASE=$release/" "$source_dir/variables.env" > "$stage/plane-aio/variables.env"
"$source_dir/../../laravel/package.sh" "$release" "$stage/native.tar.gz"
tar -xzf "$stage/native.tar.gz" -C "$stage/plane-aio"
tar -czf "$archive" -C "$stage" plane-aio
