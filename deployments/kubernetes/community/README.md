# Plane Community on Kubernetes

## Native Laravel and Svelte

The versioned chart in this checkout runs Web, Admin, Space, the database worker, the scheduler and the collaboration listener. One pod shares private storage across four containers. The chart uses a PostgreSQL database supplied by the operator. Prepare an existing namespace, database and Secret with `APP_KEY`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`. Preserve the existing application key on upgrades. A local asset disk also needs a bound or dynamically provisioned ReadWriteOnce claim in the same namespace.

```sh
helm upgrade --install plane deployments/kubernetes/community/native \
  --namespace plane --wait \
  --set-string "image=$PLANE_NATIVE_IMAGE" \
  --set-string "appUrl=https://plane.example.org,existingSecret=plane-settings,assetClaim=plane-assets" \
  --set ingress.enabled=true --set-string ingress.className=nginx --set-string ingress.tlsSecret=plane-tls
```

Set `PLANE_NATIVE_IMAGE` to the native release image available to your cluster, preferably by digest. The Ingress routes the collaboration WebSocket to port 3100 and the application to port 8080. Select the ingress class and TLS Secret for your cluster. To use S3-compatible storage, set `assetDisk=s3` and supply the S3 settings in the application Secret. The [filesystem configuration](../../../config/filesystems.php) lists the supported variables.

Before an upgrade, back up the database, the asset store and the existing keys together. A pre-install or pre-upgrade job runs the migrations against the supplied database. A pre-rollback job checks the schema against the returning application. Helm rollback restores application configuration. To recover data changed by incompatible migrations, restore the corresponding database and assets from the same backup.

The acceptance script creates its own namespace in the specified test cluster. It installs PostgreSQL and the actual chart, creates an administrator, a workspace and work items through Chromium, performs a Helm upgrade and rolls back. It checks the persisted issue identities and private volume contents after each replacement. Supply a cluster with a default storage class, `kubectl`, Helm, a locally available browser and the built native image. [Acceptance script](../../../tests/Runtime/helm_acceptance.sh)

```sh
bash tests/Runtime/helm_acceptance.sh my-disposable-context plane-native:local
```

## Reference distribution

Click on the below link to access the helm chart instructions.

[![Artifact Hub](https://img.shields.io/endpoint?url=https://artifacthub.io/badge/repository/makeplane)](https://artifacthub.io/packages/helm/makeplane/plane-ce)

Quick install:

```bash
helm repo add makeplane https://helm.plane.so/
helm repo update
helm install plane makeplane/plane-ce --namespace plane-ce --create-namespace
```

See the [Kubernetes self-hosting guide](https://developers.plane.so/self-hosting/methods/kubernetes) for the values you need to set (domain, ingress, external services).
