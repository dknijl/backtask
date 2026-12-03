#!/usr/bin/env bash
# Shared source and extracted-release file layout.
files=(manage.sh distribution.sh compose.yml standalone.yml aio.yml swarm.sh swarm.yml Caddyfile README.md)

copy_distribution() {
    local target=$1 file
    for file in "${files[@]}"; do
        [[ "$dist/$file" == "$target/$file" ]] || cp "$dist/$file" "$target/$file"
    done
    if [[ -f "$dist/plane-native-chart.tgz" ]]; then
        [[ "$dist" == "$target" ]] || cp "$dist/plane-native-chart.tgz" "$target/"
    else
        local charts="$dist/../kubernetes/community"
        tar -czf "$target/plane-native-chart.tgz" -C "$charts" native
    fi
}
