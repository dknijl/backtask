# Office document previews

The preview worker runs the ONLYOFFICE Docs file converter (x2t) in a Linux container. PHP authorizes the original file and places a temporary copy in a private directory. The browser receives a PDF from the same Laravel route. The worker has no network, published ports, Docker socket or access to the application database. Original PDFs open directly in the application.

## Local SQLite installation

Install Docker Engine and Docker Compose. From the checkout, run `./deployments/onlyoffice/start.sh` as the user who runs `php artisan serve`. It creates `storage/framework/plane/onlyoffice` with private permissions and waits for the worker to become healthy. The image supports Linux amd64 and arm64.

To stop this instance, run `docker stop plane-preview-onlyoffice-1`. Run the start script again to resume it.

## Containerized Laravel

Mount a private host directory into the **web** container at `/var/www/plane/storage/framework/plane/onlyoffice`. Alternatively mount a dedicated Docker volume at that path on the web service and at `/spool` on the converter service. The two mounts must refer to the same directory. Set the directory's owner to the web process's numeric UID and GID, and keep its permissions at 0700. The native Apache image runs as www-data (33:33).

For example, after adding `/srv/plane-preview:/var/www/plane/storage/framework/plane/onlyoffice` to the web service's volumes and recreating the web container, start the separate preview service on the same host:

```sh
sudo install -d -m 0700 -o 33 -g 33 /srv/plane-preview
ONLYOFFICE_PREVIEW_SPOOL=/srv/plane-preview PLANE_PREVIEW_UID=33 PLANE_PREVIEW_GID=33 ./deployments/onlyoffice/start.sh
```

If Laravel uses a different path **inside** its container, set `ONLYOFFICE_PREVIEW_SPOOL` in its environment to that path as well. Each web replica needs access to an active preview worker through its local spool. A worker processes one conversion at a time. Only the web service and the converter operating on its behalf should have access to their shared directory.

## File handling

Office previews accept DOC/DOCX, XLS/XLSX and PPT/PPTX. Conversion is bounded to 64 MiB per input or output file and 35 seconds of conversion time. Source and rendered copies are removed when the request completes. The worker also cleans up abandoned jobs after five minutes. When the worker is unavailable or a document cannot be converted, the app keeps the original download available.
