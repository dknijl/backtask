# Native Community installation

The default project checkout runs with SQLite and `php artisan serve`. These launchers run the same application from an OCI image. Docker Compose and Bash are required. Set `DOCKER_CONTEXT` to select an engine for the whole command. Each prepared installation receives its own Compose project name, keys and volumes.

## Install

From a source checkout, run the Community CLI with the native selector. By default it builds `plane-native:local` when the image is missing, then starts PostgreSQL, a one-shot migration, Apache, the queue worker, the scheduler, collaboration and Caddy.

```sh
export PLANE_INSTALL_DIR="$PWD/plane-native-install"
export PLANE_PORT=8088
deployments/cli/community/install.sh native install
```

For a release, extract `plane-native-launcher.tar.gz` next to `setup.sh`, then run `./setup.sh native install`. The versioned launcher selects the matching native release image. The resulting `manage.sh` is also usable directly. To use an existing image, set `PLANE_NATIVE_IMAGE` before preparing the installation. To rebuild from source, run `manage.sh build` with `PLANE_SOURCE_DIR` set to the checkout.

Open the published URL, create the first administrator at `/god-mode/` and sign in to Web at `/`. To configure the origin, SMTP or other instance settings before launch, run `prepare`, edit the private `native.env`, then run `start`. Repeated preparation preserves the existing keys. Set `PLANE_BIND_ADDRESS` explicitly in that file for an externally reachable Compose port. Configure TLS and the matching HTTPS `APP_URL` on the site's reverse proxy.

## Standalone SQLite container

Set `PLANE_LAYOUT=standalone` before running the native Community CLI in a separate installation directory. The image runs the managed Artisan listener, worker, scheduler and collaborative documents. SQLite, sessions and private files persist through the named volume plus `APP_KEY` in `native.env`. Default Compose port publishing binds to loopback.

## AIO with external PostgreSQL

Run `deployments/aio/community/launch.sh native prepare` with a dedicated `PLANE_INSTALL_DIR`, `APP_URL` and `PLANE_PORT`. From an extracted release, run `PLANE_LAYOUT=aio ./manage.sh prepare`. Set `DATABASE_URL` in the resulting private `native.env` and run `./manage.sh start` inside the installation. For external S3, set `PLANE_ASSET_DISK=s3` and the `AWS_*` credentials, endpoint, region and bucket. The AIO launcher can import these values, the Django-compatible `SECRET_KEY`, an existing `APP_KEY` and SMTP settings from a one-line-per-variable `PLANE_AIO_ENV_FILE`. Keep the native installation's generated key with the backups. Set `PLANE_AIO_NETWORK` before preparation when PostgreSQL or S3 hostnames belong to an existing Docker network.

The AIO image command is `plane-native-aio`. It migrates before accepting traffic, then replaces its startup shell with `php artisan serve` as PID 1. The listener supervises private HTTP, queue and scheduler processes. Docker sends TERM and allows 65 seconds for stopping. The application drains accepted HTTP requests and gives the current worker up to 50 seconds to complete its 45-second job. It restarts a failed worker up to three times a minute. Configure an external TLS proxy for public access.

### Upgrade the released v1.5.1 Supervisor AIO

1. Keep the original `plane.env`, release image, PostgreSQL and S3 backups. Quiesce ingress, stop scheduling new jobs, finish or reconcile in-flight Celery tasks and external deliveries, then stop the previous AIO. With its writers stopped, restore a PostgreSQL dump into a separate database and copy its bucket, preserving every key, into a separate bucket. Retain the original data until rollback is no longer needed.
2. Supply the original `plane.env` through `PLANE_AIO_ENV_FILE`, the PostgreSQL URL of the restored copy through `PLANE_AIO_COPY_URL`, and the copied bucket name through `PLANE_AIO_COPY_BUCKET`. Use `PLANE_AIO_NETWORK` when its services use a Docker network. Keep credentials out of shared terminal history. Run `./aio-upgrade.sh migrate` from the extracted native launcher. It uses the pinned v1.5.1 image with pulls disabled, verifies the recorded Django migrations and applies the two retained upstream migrations. It also completes legacy multipart attachment metadata when the matching scoped activity and actual S3 object both exist. A missing expected object stops the upgrade for reconciliation. Repeating the step on the same Django-only copy is supported.
3. Create a private copy of the old environment with its `DATABASE_URL` and `AWS_S3_BUCKET_NAME` changed to the verified targets. Select this file for native preparation with `PLANE_AIO_ENV_FILE`, set `PLANE_ADOPT_DATABASE=true`, and start the native AIO as above. Verify the former account's login, private issue, attachments and worker before routing users to it. Existing member and administrator browsers may need to sign in again.
4. To return to v1.5.1, freeze native writes and drain native deliveries first. Snapshot the database and bucket together. Start the retained previous AIO with the exact post-cutover copy and original Django key. Verify post-cutover issues and the retained attachment before opening ingress. The native ledger and extensions are preserved for reopening the native release. Rollback verification here covers shared fields of issues and attachments. Preserve data from native-only features for the next native start.

The migration helper prints its architecture-specific reference with `./aio-upgrade.sh image`. On a connected staging machine pull that reference and run `./aio-upgrade.sh bundle-image plane-aio-v1.5.1-migration.tar.gz`. Transfer it with a separately verified checksum. On the offline target run `docker image load -i plane-aio-v1.5.1-migration.tar.gz` before the upgrade. Published migration archives have the architecture in their filenames. A fresh native installation only requires the native offline bundle.

## Backup and restore

Stop the source before capturing a consistent local snapshot. Restart it as soon as the backup completes. The backup directory is private and includes the installation secrets. Secure the directory and transport it using the same controls as your production credentials.

```sh
./manage.sh stop
./manage.sh backup /secure/backups/plane-1
./manage.sh start
```

On a new installation or engine, load the matching application and infrastructure images, then run the restore command with a new installation directory. It verifies SHA-256 checksums and requires unused target volumes. The copied configuration supplies the original key, database credentials and layout. The new installation's project name and public origin are independent. A PostgreSQL physical backup requires the same major version and a compatible processor architecture and storage format. The image IDs in `images.tsv` identify the source containers.

```sh
PLANE_INSTALL_DIR="$PWD/restored" PLANE_PORT=8090 ./manage.sh restore /secure/backups/plane-1
```

For an external database or S3, stop application writers and capture the database and the object store at the same cutover boundary using their own snapshot facilities. When supplying external secrets, preserve the original `APP_KEY` and Django-compatible `SECRET_KEY` alongside the backups.

## Offline installation

From a configured online installation with the selected images present locally, run `./manage.sh bundle /secure/export/plane-native`. It includes the images for that engine's architecture, Compose and Swarm launchers, their checksums and the Helm chart. It omits installation credentials. A published architecture-specific tar contains the same directory.

On an offline engine, extract the package and run these commands. A restore can replace the last command.

```sh
cd plane-native
./manage.sh load .
export PLANE_OFFLINE=1
export PLANE_INSTALL_DIR="$PWD/../installation"
./manage.sh install
```

Helm operators can install `plane-native-chart.tgz` with the loaded native image and their own PostgreSQL service, secrets and asset claim. The Swarm command below runs with images already available on the storage manager.

## Swarm

On a Swarm manager, choose a separate installation directory and port. From a checkout, run `deployments/swarm/community/swarm.sh native install`. In a released or offline bundle run `./swarm.sh install`. It provisions the PostgreSQL service, scales writers and ingress down for the migration, then starts the application roles. A failed migration leaves ingress closed. The application key, database password, SMTP password and optional Django-compatible key are mounted in running services as Docker secrets. Updating a configured value creates a new immutable secret. Inspect `./swarm.sh status` and `docker stack ps STACK` for service and task status. Swarm publishes the chosen port in host mode. Apply the host's ingress firewall before exposing it.

This local-volume layout keeps the database and asset-reading services on the original storage manager. They can restart on that node. Replicating storage across several nodes requires an operator-provided database and shared object store. The standalone and Compose backup commands cover the two Compose layouts.
