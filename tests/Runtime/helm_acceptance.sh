#!/usr/bin/env bash
# Exercise a local native image on a disposable namespace in an explicitly selected cluster.
set -euo pipefail
: "${1:?Pass the Kubernetes context of a disposable cluster}"
: "${2:?Pass the tag of a native image available on every worker}"
context=$1
image=$2
namespace=plane-native-test-$(openssl rand -hex 4)
chart=deployments/kubernetes/community/native
scratch=$(mktemp -d)
k=(kubectl --context "$context" --namespace "$namespace")
h=(helm --kube-context "$context" --namespace "$namespace")
kubectl --context "$context" create namespace "$namespace"
cleanup() {
    "${k[@]}" delete namespace "$namespace" --wait=false >/dev/null || true
    rm -rf "$scratch"
}
trap cleanup EXIT
umask 077
{
    echo "APP_KEY=base64:$(openssl rand -base64 32)"
    echo "DB_PASSWORD=$(openssl rand -hex 24)"
    echo DB_DATABASE=plane
    echo DB_USERNAME=plane
    echo DB_HOST=database
} > "$scratch/settings"
"${k[@]}" create secret generic plane-settings --from-env-file="$scratch/settings"
cat <<'YAML' | "${k[@]}" apply -f -
apiVersion: v1
kind: PersistentVolumeClaim
metadata: {name: private-assets}
spec:
  accessModes: [ReadWriteOnce]
  resources: {requests: {storage: 64Mi}}
---
apiVersion: v1
kind: Service
metadata: {name: database}
spec:
  selector: {app: database}
  ports: [{port: 5432}]
---
apiVersion: apps/v1
kind: Deployment
metadata: {name: database}
spec:
  replicas: 1
  selector: {matchLabels: {app: database}}
  template:
    metadata: {labels: {app: database}}
    spec:
      containers:
        - name: postgres
          image: postgres:15.7-alpine
          env:
            - {name: POSTGRES_USER, value: plane}
            - {name: POSTGRES_DB, value: plane}
            - name: POSTGRES_PASSWORD
              valueFrom: {secretKeyRef: {name: plane-settings, key: DB_PASSWORD}}
          readinessProbe:
            exec: {command: [pg_isready, -U, plane, -d, plane]}
            periodSeconds: 3
YAML
"${k[@]}" rollout status deploy/database --timeout=2m
port=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()')
origin=http://127.0.0.1:$port
values=(--set-string "image=$image,appUrl=$origin,existingSecret=plane-settings,assetClaim=private-assets")
"${h[@]}" install plane "$chart" "${values[@]}" --wait --timeout 5m
"${k[@]}" port-forward svc/plane-native "$port":8080 > "$scratch/port-forward" 2>&1 &
forward=$!
trap 'kill "$forward" 2>/dev/null || true; cleanup' EXIT
curl -fsS --retry 15 --retry-connrefused --retry-delay 1 "$origin/health"
PLANE_TEST_FRESH_URL=$origin node --test tests/frontend/browser/identity.test.mjs
kill "$forward"
wait "$forward" || true
trap cleanup EXIT
db() { "${k[@]}" exec deploy/database -- psql -U plane -d plane -A -t -c "$1"; }
snapshot() { db 'SELECT id, name, sequence_id FROM issues ORDER BY id'; }
before=$(snapshot)
[[ -n $before ]]
# The upload volume must remain available across pod replacement as well as DB writes.
"${k[@]}" exec deploy/plane-native -c web -- sh -ec 'echo private-receipt > storage/framework/plane/assets/helm-acceptance'
check() {
    "${k[@]}" rollout status deploy/plane-native --timeout=3m
    [[ $(snapshot) == "$before" ]]
    "${k[@]}" exec deploy/plane-native -c web -- php artisan plane:database-preflight
    "${k[@]}" exec deploy/plane-native -c worker -- sh -ec 'test "$(cat storage/framework/plane/assets/helm-acceptance)" = private-receipt'
    "${k[@]}" exec deploy/plane-native -c web -- php -r 'exit(json_decode(file_get_contents("http://127.0.0.1:8080/health"),true)["status"]==="OK" && fsockopen("127.0.0.1",3100) ? 0 : 1);'
}
"${h[@]}" upgrade plane "$chart" "${values[@]}" --set-string resources.requests.memory=24Mi --wait --timeout 5m
check
"${h[@]}" rollback plane 1 --wait --timeout 5m
check
"${h[@]}" history plane
