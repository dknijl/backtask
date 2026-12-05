# Office document previews

The preview worker runs the ONLYOFFICE Docs file converter (x2t) in a Linux container. PHP authorizes the original file and places a temporary copy in a private directory. The browser receives a PDF from the same Laravel route. The worker has no network, published ports, Docker socket or access to the application database. Original PDFs open directly in the application.

## Local SQLite installation

Install Docker Engine, Compose, Python 3 with venv support, and Laravel's Composer dependencies. Run `sudo ./deployments/onlyoffice/start.sh` from the checkout. With PHP-FPM, pass the pool identity, for example `--php-user www-data:www-data`. The launcher defaults to the invoking user under sudo. It repairs the private spool and starts the worker with the selected numeric IDs. On Linux, install `acl` if the PHP user needs traversal of the default spool's parent directory.

The launcher also checks MarkItDown and its PDF, DOCX, XLSX and PPTX dependencies. The default environment is `.venv` in the checkout. If it needs replacement, the previous environment is kept under `.venv-backup.*/.venv`. To use an existing virtualenv, set `PLANE_MARKITDOWN_PYTHON` in Laravel's environment to its Python executable. The PHP and indexing users must be able to run that interpreter. Restart long-running indexing workers after changing their configuration.

A successful run prints both `ONLYOFFICE converted the test DOCX to PDF.` and `MarkItDown extracted the test DOCX text.` The checks run as the selected PHP user and use Laravel's configured spool. If Compose fails to start the service, the launcher prints the container status and recent logs.

To stop this instance, run `docker stop plane-preview-onlyoffice-1`. Run the start script again to resume it.

## Containerized Laravel

Mount a private host directory into the **web** container at `/var/www/plane/storage/framework/plane/onlyoffice`. Alternatively mount a dedicated Docker volume at that path on the web service and at `/spool` on the converter service. The two mounts must refer to the same directory. Set the directory's owner to the web process's numeric UID and GID, and keep its permissions at 0700. The native Apache image runs as www-data (33:33).

For example, after adding `/srv/plane-preview:/var/www/plane/storage/framework/plane/onlyoffice` to the web service's volumes and recreating the web container, start the separate preview service on the same host:

```sh
sudo env ONLYOFFICE_PREVIEW_SPOOL=/srv/plane-preview PLANE_PREVIEW_UID=33 PLANE_PREVIEW_GID=33 ./deployments/onlyoffice/start.sh --worker-only
```

Worker-only mode prepares the host spool and waits for the converter heartbeat. Install MarkItDown inside the Laravel indexing container in this layout.

If Laravel uses a different path **inside** its container, set `ONLYOFFICE_PREVIEW_SPOOL` in its environment to that path as well. Each web replica needs access to an active preview worker through its local spool. A worker processes one conversion at a time. Only the web service and the converter operating on its behalf should have access to their shared directory.

## File handling

Office previews accept DOC/DOCX, XLS/XLSX and PPT/PPTX. Conversion is bounded to 64 MiB per input or output file and 35 seconds of conversion time. Source and rendered copies are removed when the request completes. The worker also cleans up abandoned jobs after five minutes. When the worker is unavailable or a document cannot be converted, the app keeps the original download available.
