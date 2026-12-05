# Local Laravel installation

Install Composer, PHP 8.4 or later with PDO SQLite, DOM, GD (PNG and JPEG support), mbstring, OpenSSL, cURL, pcntl, Phar, POSIX, sockets and ZIP, and Node 22.22 or later with npm. The managed launcher supports Unix-like hosts. Run the following commands at the repository root for a new installation.

```sh
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm ci
npm run build
php artisan serve
```

Open `http://127.0.0.1:8000/`. A fresh installation takes you to `/god-mode/` to register the first instance administrator. Then sign in to the main application and create a workspace. It is the boundary for a team's projects, users and invitations. The workspace owner can invite a colleague, copy the invitation link, choose a role and manage project membership. The colleague can register with the invited email address. The copyable link supports local onboarding without an SMTP service. The admin console and the main application use independent sessions.

## Search uploaded files

Workspace command search includes issue attachments and files attached to Plane documents. Backtask also includes shared project files and Wiki attachments in command search and its workspace library. A result opens the containing issue, document, Wiki page or file folder. Names become searchable when the attachment is listed. The database worker extracts text from PDF, DOCX, XLSX, PPTX, TXT, Markdown, CSV, TSV, LOG and JSON files. It uses PHP locally, with no conversion service or network transfer. Access is checked against the current project, issue or page each time search runs.

The managed launcher starts the worker and scheduler. Every minute the scheduler queues up to 200 previously unindexed files per source. For an existing installation, run `php artisan plane:index-attachments --limit=1000` to queue a larger batch. Continue running the database worker on the `domain` queue. After restoring missing bytes or replacing an unreadable source, run `php artisan plane:index-attachments --retry` to try those files again.

SQLite stores a compressed search form when normalization changes the extracted text and compression saves space. SQLite 3.43 or later with FTS5 trigram support uses a contentless index to identify selective matches. New or changed records participate immediately. The database checks current text, project grants and document visibility in the query that returns the matches. Short terms, large candidate sets and SQLite builds without the optional tokenizer use exact substring matching. [SQLite trigram tokenizer](https://www.sqlite.org/fts5.html#the_trigram_tokenizer) · [Mutation and authorization tests](../../tests/Feature/Rewrite/AttachmentIndexContractTest.php)

Run `php vendor/bin/phpunit tests/rewrite/AttachmentSearchBenchmark.php` to create a disposable SQLite database with 16,000 attachments split evenly across four sources. The benchmark measures a total count and the first 25 results with snippets and authorized context URLs. It checks six response digests and prints the selective query plan. With PHP 8.6.0 and SQLite 3.54.1, nine interleaved warm samples per implementation gave the following medians and 95th percentiles in milliseconds. The run excludes HTTP, browser rendering and initial extraction. [Reproducible benchmark](../../tests/rewrite/AttachmentSearchBenchmark.php)

| Reader and search | Visible matches | Prior p50 / p95 | Indexed p50 / p95 |
| --- | ---: | ---: | ---: |
| Owner, selective body | 4 | 417.1 / 432.6 | 3.0 / 3.1 |
| Owner, filename | 1 | 437.6 / 447.3 | 3.1 / 3.2 |
| Owner, broad body | 16,000 | 800.1 / 827.5 | 238.8 / 246.5 |
| Restricted guest, selective body | 1 | 107.3 / 121.6 | 2.4 / 3.4 |
| Restricted guest, filename | 1 | 111.6 / 114.3 | 2.9 / 3.2 |
| Restricted guest, broad body | 4,000 | 212.5 / 270.2 | 60.4 / 73.7 |

The extracted corpus occupied 29,332,815 bytes. The database grew from 54,525,952 to 78,270,464 bytes after the 1.07-second backfill. Broad searches still count every visible match, then order the result page. The selective plan materializes a small list from FTS5 and uses indexed attachment IDs to check access.

Extraction accepts files up to 8 MiB and retains the first 128 KiB of UTF-8 text. Each subprocess has a 10-second timeout and 128 MiB memory limit. Office packages are limited to 2,048 entries and 12 MiB of selected uncompressed XML. Password-protected, unsupported and unreadable files remain searchable by name. Scanned PDFs require a text layer for body search. The file-type selection and separation of upload, backfill and extraction follow JIN's published design. [JIN file type resolver](https://github.com/askdkc/jin/blob/63b5bd754f6ad1f3d938da157fa110e5ea6002ea/app/Support/StoredFileContentTypeResolver.php) · [JIN extraction job](https://github.com/askdkc/jin/blob/63b5bd754f6ad1f3d938da157fa110e5ea6002ea/app/Jobs/ExtractStoredFileContent.php) · [Attachment search tests](../../tests/Feature/Rewrite/AttachmentSearchTest.php)

## Local files and restart

Accept the SQLite file creation prompt during `php artisan migrate`. The managed SQLite server applies pending migrations and seeds the instance on startup. The foreground process serves Web, Admin and Space and supervises the queue worker, scheduler and collaboration socket. Stop it with Ctrl+C. Restart it with the same command. The npm-installed document codec handles local collaboration. The Linux image can use the compiled codec.

| Location | Contents |
| --- | --- |
| `database/database.sqlite` (existing installations may use `storage/framework/plane/database.sqlite`) | Accounts, workspace and project memberships, issues, document versions, queues and sessions |
| `.env` | Application key written by `php artisan key:generate` |
| `storage/framework/plane/assets/` | Uploaded objects. Private URLs check the current session and project membership before returning bytes |

### Back up and restore a local installation

1. Stop `php artisan serve` with Ctrl+C and wait for the shell prompt. Stop any separately started worker, scheduler or process that can write to this installation.
2. Copy the SQLite database (including any companion files) and the entire `storage/framework/plane/` directory to private backup storage, preserving file permissions. Keep the files in their original relative locations. If you set `PLANE_STORAGE_PATH`, copy that directory. If you set a separate `DB_DATABASE`, also copy that database and its companion files. Back up the original `APP_KEY` from `.env` or your secret store.
3. Restore into an empty installation directory with the same layout and permissions. Set the original `APP_KEY` before starting the server. For older installations, copy the value of the old `app.key` into `APP_KEY` and set `DB_DATABASE` to the absolute path of the restored SQLite file. Open an existing workspace and download a private attachment using a member account to check both the database and the upload store.

Keep the database, key and uploads outside the public web root. The local runtime acceptance test restores a stopped installation into a second directory and checks the original login session, issue and attachment bytes.

## Team and project access

An instance administrator configures the installation. Workspace membership controls admission to the team. Project membership controls access to private work items, pages, attachments and project settings. Members of another workspace cannot access these records using a known ID. The project can grant guests broader read access. A restricted guest sees their own issues. A workspace guest retains guest restrictions even when a restored project membership carries a higher role. A private page is visible to its owner. Removing a membership takes effect on subsequent requests and protected downloads through the user's existing session.

| Team task | Where to find it | Who can use it |
| --- | --- | --- |
| Manage the workspace logo | Workspace settings | Active members can see the logo. Workspace admins can replace or remove it. Logos are served as public images. |
| Configure workflow states and labels | Project settings | Project and workspace admins can manage settings for projects they belong to. Members and guests can read them. Standard mode protects states in use. In Backlog compatibility mode, admins can preview affected issues and drafts and move them to a successor state when deleting the old state. |
| Archive and restore work items | Work item, then the project's Archives screen | Project members and admins can archive completed or cancelled items and restore them. The creator or a project admin can delete an item. |
| Save an issue filter | Views in the workspace or in a project with Views enabled | Owners can edit their views and keep them private or share them. A shared view filters its issue list for each reader. |
| Generate a personal API token | Profile → Access Tokens | The owner sees the secret once. The key follows their current project permissions, including after they lose access. |
| Export CSV, JSON or Excel | Workspace settings → Exports | Workspace members and admins can export accessible projects. Downloading requires the requesting account and continued permission to read the exported issues. |

## Verification

Run `php vendor/bin/phpunit` for the local database and permission tests. Run `npm run check:frontend` and `npm run test:frontend` for the three entries. The browser test starts its own server and SQLite directory. A locally installed Chrome or Chromium is required. Run `npm run test:frontend:sqlite` for the team journey. The runtime integration test also exercises queue recovery, a real local SMTP sink, two editing clients and restart. Its additional test programs are listed in the script. [Runtime acceptance](../../tests/Runtime/serve_acceptance.py) · [Browser tests](../../tests/frontend/browser/) · [Team and file tests](../../tests/Feature/Rewrite/)

Set `PLANE_TEST_EXTENDED=1` when running `npm run test:frontend:sqlite` to exercise private uploads, shared views, logo replacement, public feedback, archives, and export downloads in Chrome. Run `python3 tests/Runtime/export_acceptance.py` to stop the server with exports still queued, restart it and open all three generated formats. [Export recovery test](../../tests/Runtime/export_acceptance.py)

## PostgreSQL and release qualification

An existing installation can explicitly use `DB_CONNECTION=pgsql` and the PostgreSQL PHP driver. The read-only `php artisan plane:database-preflight` checks the database definitions and migration history. The recorded reference is Git revision `3c7712eada85ef1014d0e2dae5b2f21ce5275d16` plus the archived working-tree changes. [Reference manifest](reference/manifest.txt)

| Source | Adoption status |
| --- | --- |
| Empty SQLite | Native local installation, with file-backed tests and browser coverage |
| Empty PostgreSQL | Native schema and seed exercised on PostgreSQL 15 and 16 |
| Django database at `db.0126` and `license.0007` | The synthetic tenant was restored to a separate PostgreSQL database, adopted with explicit opt-in, and checked against the original Django responses |
| Recorded auth pilot | Preflight recognizes the pilot schema and 11 migrations. Production cutover also requires checking existing sessions, encrypted settings and outstanding deliveries using the operator's restored copy |
| Other Django or pilot schemas | Preflight refuses unrecognized schemas. An upgrade path from older versions has not been qualified |

Standard Web, Admin and Space have a 110-state comparison against the reference clients. Workspaces use Backlog compatibility by default. Administrators can turn it off under Settings → General to use the standard Plane interface. Existing saved settings take precedence. Its separate ledger records the 95 planned entries, including seven exclusions. Local tests use actual browser sessions, SQLite or PostgreSQL, private uploads, a mail sink and collaboration clients. The historical comparison clients remain available in [commit 591be89](https://github.com/dknijl/backtask/tree/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps). [Standard UI comparison](frontend-reference.md) · [Compatibility mode and roles](backtask.md)

The local release rehearsals cover native Compose, an offline restore and the native Helm chart on a disposable cluster. A Helm rollback to a previous application configuration was exercised with populated storage. A separate PostgreSQL rehearsal switched back to the archived Django application after new account, password, issue, comment, document, invitation, publication and attachment writes, then reopened the independent Wiki in Laravel. [Archived rollback rehearsal](https://github.com/dknijl/backtask/blob/591be89/docs/rewrite-inventory/operations-work.md#rehearse-the-historical-django-handoff) Live OAuth callbacks at the hosted providers and deployment against the operator’s production data remain separate release gates. [Native Helm chart](../../deployments/kubernetes/community/README.md) · [Release criteria](../full-rewrite.md)

Run `php tests/rewrite/route_inventory.php --details` to see the native handler and the reference Django handler for each of the 695 frozen method-and-path entries. The summary groups unmatched entries by the reference result. The archived Django action guard rejected some inherited actions with HTTP 405. Other archived URL patterns passed named arguments their mapped method could not accept. A dispatch match still requires a feature test for permissions and persisted effects. [Dispatch comparison](../../tests/rewrite/route_inventory.php) · [Reference classification](reference-methods.csv)

Run `PLANE_UI_GALLERY=1 node tests/rewrite/frontend_screens.mjs` after `npm run build` to capture Web, Admin and Space at desktop and mobile widths in a disposable SQLite installation. To open the screenshots and diagnostics together, pass the printed directory to `node tests/rewrite/frontend_gallery_report.mjs <directory>` and open its `index.html`.

The original reference resolver and its toolchain are available in the [archived checkout](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/tests/rewrite/reference_methods.py).


The native OCI image includes the source used for its application, the lockfiles, fonts, notices and build instructions. In the installed Web application the Help menu downloads that source archive. The same origin serves `/distribution/plane-native-source.tar.gz`, `/distribution/LICENSE.txt` and the bundled frontend dependency notices at `/build/third-party-licenses.md`. Source archives are assembled from build inputs before the installation creates users, keys, uploads or a database.

The packaging workflow inventories the modules in all three browser entries and checks that they resolve to the native application. To repeat the inventory locally, run `node tests/rewrite/frontend_modules.mjs vite-modules.json`. For a built image, run `docker save -o plane-image.tar IMAGE`, then `python3 tests/rewrite/image_inventory.py plane-image.tar executables.json` and `syft scan docker-archive:plane-image.tar -o cyclonedx-json=sbom.json`. Use a separate archive for each CPU architecture. [Packaging workflow](../../.github/workflows/laravel-packaging.yml)

The [background work and operator commands](background.md) list maps the retained management commands and schedules to native entry points, including issue numbering repair, membership recovery, SMTP checks and the work-item and Wiki trash retention period.
