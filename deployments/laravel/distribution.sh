#!/usr/bin/env bash
# Shared source and extracted-release file layout.
files=(manage.sh distribution.sh compose.yml standalone.yml aio.yml swarm.sh swarm.yml Caddyfile README.md aio-upgrade.sh aio-upgrade.py)

pack_v151() {
    local source="$dist/../.."
    tar -czf "$1" -C "$source/apps/api/plane" db/migrations/0126_project_issue_panel_japanese_default.py license/migrations/0007_disable_instance_telemetry.py \
        -C "$source/database/baseline" checkpoint.json
}

copy_distribution() {
    local target=$1 file
    for file in "${files[@]}"; do
        [[ "$dist/$file" == "$target/$file" ]] || cp "$dist/$file" "$target/$file"
    done
    if [[ -f "$dist/v151-migrations.tgz" ]]; then
        [[ "$dist" == "$target" ]] || cp "$dist/v151-migrations.tgz" "$target/"
    else
        pack_v151 "$target/v151-migrations.tgz"
    fi
    if [[ -f "$dist/plane-native-chart.tgz" ]]; then
        [[ "$dist" == "$target" ]] || cp "$dist/plane-native-chart.tgz" "$target/"
    else
        local charts="$dist/../kubernetes/community"
        tar -czf "$target/plane-native-chart.tgz" -C "$charts" native
    fi
}
