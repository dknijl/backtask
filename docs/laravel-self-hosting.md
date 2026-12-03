# Running the Laravel authentication pilot on premises

For the standalone Laravel and Svelte application, use the [native installation instructions](rewrite-inventory/local.md). The instructions below apply to the retained hybrid deployment and its existing installations.

Plane runs one PHP image as a private HTTP service and, when selected, as a database queue worker and a scheduler. Keep Caddy as the browser entry point. Django still serves the application API, first-run instance setup, and the public Web and Space authentication routes. Only the three Admin CSRF, sign-in, and sign-out URLs go directly to Laravel. The private bridge stays on the application network.

| Setting                     | Laravel owns when set to `laravel`                                                                                         | Other supported value |
| --------------------------- | -------------------------------------------------------------------------------------------------------------------------- | --------------------- |
| `PLANE_ADMIN_AUTH_DRIVER`   | Admin sign-in, sign-out and sessions                                                                                       | `django`              |
| `PLANE_USER_AUTH_DRIVER`    | Member authentication operations delegated by the Django Web and Space endpoints                                           | `django`              |
| `PLANE_AUTH_MAIL_DRIVER`    | Queued password-reset, magic-code and email-change messages                                                                | `celery`              |
| `PLANE_NOTIFICATION_DRIVER` | Workspace/project invitations, project-member addition mail, issue email digests and individual inbox read/archive actions | `legacy`              |

Fresh source, community Docker Compose, Swarm installer and packaged AIO launcher installs use Laravel for Admin, member sessions, authentication mail and the notification operations above. Existing installations retain their configured drivers across setup and release upgrades. The downloadable release env template keeps Django/Celery fallback values for older installers. The current CLI installer selects Laravel when creating a new installation. Select each role independently and keep the driver values identical across API replicas.

## Source and local development

Run `./setup.sh` from the checkout. It creates missing env files and preserves existing keys and settings on repeat runs. The root env holds a persistent Laravel `APP_KEY` and a separate `PLANE_AUTH_BRIDGE_TOKEN`. The private PHP service listens on port 8080. The local API gateway keeps the development API address at `http://localhost:8000`. The Svelte Admin app uses `http://localhost:3001/god-mode/`.

Use the ordinary `docker compose -f docker-compose-local.yml up -d --build` and `pnpm dev` entry points. Compose runs the Laravel migrator after PostgreSQL becomes healthy. For the full standalone stack use `docker-compose.yml`. Fresh setup selects `COMPOSE_PROFILES=laravel,laravel-mail`. Use `COMPOSE_PROFILES=laravel` when running only the HTTP role. The `laravel-mail` profile adds the worker and scheduler. In an existing installation run the handoff below before selecting a new authority. The optional `admin-preview` profile serves a previously built Svelte Admin at `http://127.0.0.1:3003/god-mode/`. Use the preview origin in both backends when testing that URL.

## Community release Compose

From the installed `plane-app` directory, keep the private `plane.env` with the installation's secrets backup. The release installer creates missing `APP_KEY` and `PLANE_AUTH_BRIDGE_TOKEN` during install or upgrade. For manual provisioning supply a `base64:` prefix followed by 32 random bytes encoded in base64 for the application key, and an independent 32-byte random token for the bridge. Air-gapped installs need the matching `plane-laravel`, backend, frontend, and proxy images staged in the local registry or image store.

Set `WEB_URL` to the external origin and `ADMIN_BASE_URL` when Admin has a dedicated origin. Include the Admin origin in `CORS_ALLOWED_ORIGINS` for separate origins. Set `ADMIN_BASE_PATH` to the Svelte build's Admin prefix. The default `SESSION_SECURE_COOKIE=auto` selects Secure cookies from the configured public origins. A plain HTTP LAN install can sign in immediately. Use `true` to require Secure cookies explicitly. Match the existing cookie domain and the Admin and member session ages. Set `LARAVEL_TRUSTED_PROXIES` to the internal proxy addresses that may supply the client IP, and configure Caddy's `TRUSTED_PROXIES` for the actual load balancer addresses. With Laravel's trust list empty, requests arriving through the same proxy share its rate limit.

Point both backends to the same primary PostgreSQL database. Laravel uses `DATABASE_URL` through Compose's `DB_URL` mapping or the `PGHOST`, `POSTGRES_PORT`, `POSTGRES_DB`, `POSTGRES_USER`, and `POSTGRES_PASSWORD` settings. AIO sidecars use the equivalent `DB_*` settings directly. Configure database TLS for your server and mount its CA when using private certificates. Back up the database, uploads and application secrets together. The queue, sessions and mail delivery records are in PostgreSQL. Retain the Django `SECRET_KEY` for existing encrypted settings and outstanding legacy flows.

The CLI installer runs migrations synchronously and waits for the private HTTP service before switching the API and proxy. For manual Compose operation with a running database, stage the release before changing the drivers. Use the same Compose project name and env file throughout the handoff.

```sh
dc() { docker compose --env-file plane.env -f docker-compose.yaml "$@"; }
dc run --rm --no-deps laravel php artisan migrate --force
LARAVEL_REPLICAS=1 dc up -d --no-deps --wait laravel
```

For manual Compose, persist `LARAVEL_REPLICAS=1` when any Laravel role is selected. Set `LARAVEL_AUTH_MAIL_WORKER_REPLICAS=1` for either mail queue. Set `LARAVEL_SCHEDULER_REPLICAS=1` for either mail queue. The release CLI's `setup.sh start` defaults each enabled role to one replica. Give the worker the same instance SMTP settings and Django `SECRET_KEY` that the existing Celery mail worker uses. `SKIP_ENV_VAR=1` reads Admin-configured settings, with environment defaults. `0` reads the environment. Preserve sender, port, authentication and TLS settings. Use a local relay and validate its SMTP certificate against the worker's trusted CAs.

## Switch or roll back an authority

1. Rehearse on a restored installation. Save the old image tags, service configuration, database backup, and active drivers. Close ingress for the affected auth surface and let in-flight requests finish, including requests to long-running API replicas. For a member authority switch, pause authenticated Web, Space, and Live requests as well. A fresh Admin bootstrap remains available through Django.
2. Complete the password format preflight described under **Credential and mail recovery**.
3. Set a fresh random `PLANE_ADMIN_SESSION_EPOCH` or `PLANE_USER_SESSION_EPOCH` in the API environment for the surface being switched. Use a new value on each handoff in either direction, including rollback. Invalidate that surface's Laravel sessions while its writers are stopped. The following commands use the bundled PostgreSQL service. For external PostgreSQL run the matching SQL on that database. Execute **only** the command for the selected surface.

   ```sh
   # Admin switch
   dc exec -T plane-db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "DELETE FROM laravel_admin_sessions"'
   # Web and Space switch
   dc exec -T plane-db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "BEGIN; DELETE FROM laravel_member_sessions; DELETE FROM laravel_password_reset_tokens; DELETE FROM laravel_email_changes; DELETE FROM laravel_oauth_flows; DELETE FROM laravel_magic_challenges; COMMIT"'
   ```

   These operations intentionally require the affected users to sign in again and members to request a new Laravel reset link. Django's shared `sessions` table contains Web and Admin sessions. Leave its rows in place and use the epoch setting on the release that implements it. Keep the configured epoch when reverting to Django. Outstanding Web/Space magic codes are bound to the active member epoch. Ask recipients to request another code and restart OAuth flows in progress. Provider callback URLs remain `/auth/{google,github,gitlab,gitea}/callback/`. The PHP service needs HTTPS access to enabled providers and their trusted certificate roots.

4. Set the desired driver, roll the API and proxy together, then reopen ingress. The CLI release uses `setup.sh start`. With manual Compose use `dc up -d --no-deps api proxy`. Confirm a new Admin or member login succeeds, a signed-out session stays signed out, and an account lacking instance-admin permission still cannot open settings. Confirm the other surface can continue using its existing session.
5. For a mail switch, start the destination worker, switch the producer, then drain the previous queue on its existing workers. Keep RabbitMQ/Celery for all remaining non-auth jobs. When leaving the Laravel mail driver, retain the Laravel mail worker until `laravel_mail_jobs` has drained, including delayed and reserved work. Inspect `php artisan queue:failed` and the delivery ledger before replaying any failed delivery. Confirm password reset and magic-code mail against the local SMTP relay. A rolled-back schema remains readable during the handoff and supports later reactivation.

## Membership mail and inbox state

Django writes the membership row and its delivery receipt in one transaction. The Laravel scheduler checks committed receipts every minute and publishes jobs to the database queue. The worker resolves the current recipient, membership and invitation before sending. A removed or answered invitation becomes `obsolete`. Each job contains a receipt ID. Mail includes the invitation proof in the link fragment. Sign-in carries the link's route and IDs in its return URL and keeps the proof in the recipient's browser tab.

Celery Beat continues to schedule other periodic application tasks. Keep it running alongside the Laravel scheduler. Laravel handles read, unread, archive and unarchive for an individual notification. Django serves inbox listings, bulk actions and preferences from the same rows.

To test an invitation, seed an onboarded member with a known password, invite that address to a project, and verify its dedicated Mailpit inbox contains exactly one invitation. Set `PLANE_TEST_WEB_URL`, `PLANE_TEST_MAILPIT_URL`, `PLANE_TEST_MEMBER_EMAIL`, `PLANE_TEST_MEMBER_PASSWORD` and `PLANE_TEST_BROWSER_CHANNEL`, then run `pnpm --filter web test:project-invite-browser`. Set `PLANE_TEST_NOTIFICATION_ID` to a notification for that workspace and recipient to include the four inbox transitions. [Project invitation browser contract](../apps/web/tests/project-invitation.browser.test.ts)

Before switching back to `legacy`, direct new requests to the new driver and keep both Laravel roles running until pending and queued deliveries drain. Before enabling Laravel, leave the existing Celery workers running until their invitation tasks finish. While changing producer replicas, briefly pause invitation writes so retried requests use one implementation. Check the queue and delivery states on the primary database.

```sql
SELECT kind, state, count(*) FROM laravel_membership_deliveries GROUP BY kind, state;
SELECT count(*) AS pending_account_notices FROM laravel_account_notices;
SELECT queue, count(*) FROM laravel_mail_jobs GROUP BY queue;
SELECT uuid, failed_at FROM laravel_mail_failed_jobs WHERE queue = 'membership-mail';
```

To publish pending receipts immediately, run `dc exec laravel php artisan plane:publish-membership-mail`. The worker retries up to three times for connection failures or explicit SMTP declines. A `sending` receipt after a crash or an interrupted SMTP transaction needs the relay's delivery record. Search the relay by Message-ID `<receipt-uuid@plane.local>`. If the relay confirms delivery, run `dc exec laravel php artisan plane:membership-mail-reconcile <receipt-uuid> accepted`. If the relay confirms it never accepted the message, use `undelivered` for that receipt and run `dc exec laravel php artisan queue:retry <failed-job-uuid>` for its matching job. An unresolved receipt stays `sending`. Keep receipt and failed-job IDs distinct when recording the outcome. The scheduler also publishes pending `laravel_account_notices` to `auth-mail`. Drain this table and the queue before retiring the previous worker. For authentication mail, use its separate `laravel_mail_deliveries` ledger and the same relay confirmation procedure.

## Issue email digests

With `PLANE_NOTIFICATION_DRIVER=laravel`, the Laravel scheduler groups pending `email_notification_logs` every five minutes. Each recipient gets one email per work item with its changes grouped by actor. The existing activity producer records eligible events using the recipient’s preferences. The Laravel worker checks current preferences, account status, workspace membership, project access and guest visibility before sending. The message uses the configured on-premises Web URL. Both the HTML and plain-text parts include the work item and preferences links.

Set `EMAIL_LOG_RETENTION_DAYS` in the protected deployment env to retain finished digest deliveries for the same period as email activity logs. The default is seven days. Source installations also use `apps/api/.env` for Celery's cleanup. Running `setup.sh` copies its existing retention value to the root env when that setting is empty.

At handoff, stop the outgoing digest scheduler and wait for its current grouping run to finish. Deploy the same notification driver to Django API, Celery workers and Beat, and the Laravel scheduler. Start the incoming scheduler and leave the previous delivery workers running to drain their queued or reserved jobs. Other Celery schedules continue normally after Beat restarts. Under the Laravel driver, Beat excludes the digest even if its old schedule is still persisted in PostgreSQL, and any previously queued grouping task exits. Already published Celery send tasks can still finish. On rollback, Celery resumes grouping unclaimed rows while Laravel drains the `digest-mail` queue and its failed jobs.

```sql
SELECT count(*) FROM email_notification_logs
 WHERE deleted_at IS NULL AND processed_at IS NULL AND sent_at IS NULL AND entity_name = 'issue';
SELECT state, count(*) FROM laravel_digest_deliveries GROUP BY state;
SELECT uuid, failed_at FROM laravel_mail_failed_jobs WHERE queue = 'digest-mail';
```

Laravel commits the digest receipt, log IDs, processing timestamps and queue entry in one PostgreSQL transaction. A successful send stamps only the included logs. Rows marked processed by the old delivery system stay with it. If historical Celery logs have a processing timestamp and no sent timestamp, check the queue, worker history and SMTP relay before considering them for replay. An unknown SMTP outcome needs operator reconciliation.

To verify a restored install, change two fields on a work item subscribed to by a test member with the matching email preferences. Run `dc exec laravel php artisan plane:publish-issue-digests` and confirm the local inbox receives one message containing both changes. A duplicate invocation leaves the receipt count unchanged. For an interrupted SMTP acknowledgement, search the relay by Message-ID `<receipt-uuid@plane.local>`. Run `dc exec laravel php artisan plane:digest-mail-reconcile <receipt-uuid> accepted` after confirmed delivery. For confirmed non-delivery, use `undelivered` and then `dc exec laravel php artisan queue:retry <failed-job-uuid>`. The retry checks the recipient’s current access and preferences again.

## All-in-one image

Use the matching release's private Laravel sidecar. Run the sidecar, its migration, and the selected worker and scheduler on a user-defined Docker network shared with AIO and PostgreSQL. Give the HTTP sidecar the network alias `laravel`; its internal port is 8080. Supply `APP_KEY`, `PLANE_AUTH_BRIDGE_TOKEN`, `WEB_URL`, `DB_URL` (the AIO `DATABASE_URL`), and the URL/cookie settings described above through a protected env file. Add SMTP configuration and the Django `SECRET_KEY` to the mail worker's env file. The AIO container needs the same driver flags, epochs, bridge token and `PLANE_LARAVEL_URL=http://laravel:8080`. Its embedded Caddy serves the public routes.

```sh
docker run --rm --network plane-private --env-file laravel.env "$LARAVEL_IMAGE" php artisan migrate --force
docker run -d --name plane-laravel --network plane-private --network-alias laravel \
  --restart unless-stopped --env-file laravel.env "$LARAVEL_IMAGE"
docker run -d --name plane-auth-mail --network plane-private --restart unless-stopped \
  --stop-timeout 60 --no-healthcheck --env-file laravel-worker.env "$LARAVEL_IMAGE" \
  php artisan queue:work database --queue=auth-mail,membership-mail,digest-mail --tries=3 --timeout=45
```

For either mail queue run the worker command above and start the scheduler.

```sh
docker run -d --name plane-laravel-scheduler --network plane-private --restart unless-stopped \
  --no-healthcheck --env-file laravel.env "$LARAVEL_IMAGE" php artisan schedule:work
```

Test first-run setup, Admin/member sign-in, sign-out, a protected write, and private-bridge isolation through the public URL. The packaging checks exercise the deployed Caddy configurations and PostgreSQL image entry points. [Packaging checks](../.github/workflows/laravel-packaging.yml)

## Other deployment formats

The Swarm manager runs one migration task and waits for the private services before updating ingress. The AIO launcher creates a private Compose network and runs the migration, HTTP service, worker and scheduler alongside the unchanged application processes. Direct AIO image deployments retain their current driver configuration. The Kubernetes directory references a separately distributed Helm chart. [Swarm installation](../deployments/cli/community/README.md) · [AIO launcher and existing-install handoff](../deployments/aio/community/README.md)

## Credential and mail recovery

Before opting an existing installation into Laravel, run `dc run --rm --no-deps laravel php artisan plane:auth-preflight` against a restored database. Use `--admin-only` for an Admin-only cutover. The report counts password formats and exits unsuccessfully for unsupported formats, including scrypt. Resolve these accounts through the existing password reset flow or the operator command, then run preflight again. For offline recovery, run `python manage.py reset_password EMAIL` in the API container and enter the new password at the prompt. Retain both application keys alongside the backup.

During a member cutover, the transaction above also invalidates pending email changes, magic codes and OAuth handshakes. Users can request a fresh code, email change or provider login once sign-in reopens.

The auth worker retries connection failures and explicit SMTP refusals. When a connection drops after the worker begins sending, check the relay for the Message-ID `<receipt@plane.local>` from the failed job. Record the relay's confirmed outcome with `php artisan plane:auth-mail-reconcile RECEIPT accepted` or `php artisan plane:auth-mail-reconcile RECEIPT undelivered`. For confirmed non-delivery, run `php artisan queue:retry FAILED_JOB_UUID` before the challenge expires. If the relay cannot confirm either outcome, request a new challenge. [Laravel failed jobs](https://laravel.com/docs/13.x/queues#dealing-with-failed-jobs)

## Verify a restored installation

The community installer’s Backup Data action creates a private directory containing `plane.env`, `pgdata.tar.gz` and the existing service volume archives. It uses PostgreSQL’s online base backup so the bundled database can recover to a consistent state. Protect this directory as a secrets backup. On a replacement host, restore the matching configuration before starting services. If the public origin or database address changes, edit the restored configuration while keeping `APP_KEY`, `SECRET_KEY`, `PLANE_AUTH_BRIDGE_TOKEN`, selected drivers and epochs. External PostgreSQL and storage need their own backup and restore procedures.

Use disposable accounts, enabled signup and a local Mailpit inbox. The acceptance script creates Web and Space users, follows reset links, exercises magic sign-in and changes the verified address. It checks delivery to both mailboxes and revoked sessions. An optional second API endpoint on the same database checks password and UUID continuity after rollback.

```sh
cd apps/api
uv run python tests/laravel_auth_acceptance.py --origin "$PLANE_TEST_ORIGIN" --mailpit "$PLANE_TEST_MAILPIT" \
  --rollback-origin "$PLANE_TEST_DJANGO_ORIGIN"
```

To exercise the actual Svelte recovery pages from email, export `PLANE_TEST_ORIGIN`, `PLANE_TEST_MAILPIT` and the installed `PLANE_TEST_BROWSER_CHANNEL`, then run `pnpm --filter admin test:member-recovery-browser` from the repository root. The installation also needs a running auth queue worker. [Browser contract](../apps/admin-svelte/tests/member-recovery.browser.test.ts)

In a loopback development rehearsal against one populated PostgreSQL 16 database, 30 authenticated reads per driver of `GET /api/users/session/` gave a median of 3.55 ms for Django sessions and 7.58 ms for Laravel sessions validated through the private bridge. The 95th percentiles were 3.98 ms and 8.11 ms. Requests alternated between backends after six warm-ups each and checked the same user UUID’s email. Both timings include the same Django view and serializer. Production concurrency, networking and PHP runtime configuration require measurement on the target host.

To verify the signed-in Web account forms, provide a disposable, onboarded member with an automatically generated password. Enable magic login and direct mail to Mailpit. Set `PLANE_TEST_WEB_URL`, `PLANE_TEST_MAILPIT_URL`, `PLANE_TEST_DISPOSABLE_AUTOSET_EMAIL` and the installed `PLANE_TEST_BROWSER_CHANNEL`, then run `pnpm --filter web test:account-settings-browser`. This test sets a password, rotates it, changes the email address and signs in again. [Account settings browser contract](../apps/web/tests/account-settings.browser.test.ts)
