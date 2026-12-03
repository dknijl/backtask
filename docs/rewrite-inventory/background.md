# Local background work and operator commands

Historical rewrite record. Source paths and comparison commands refer to the [archived checkout](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/docs/rewrite-inventory/background.md). Current installation and verification instructions are in the [local guide](local.md).


Run the commands below from the repository root with `php artisan`. The normal `serve` entry point starts the database queue worker and scheduler. After restoring a supported PostgreSQL database, run `plane:database-preflight` on the restored copy before opting in to adoption. The reference inventory records 46 Celery functions, 12 schedule entries and 22 management commands. [Inventory](operations.csv) · [Local operations](local.md) · [Database adoption and upgrade tests](../../tests/Feature/Rewrite/DatabaseCheckpointTest.php)

## Schedules and retention

| Fresh UTC cadence | Native command | Effect |
| --- | --- | --- |
| Every 5 minutes | `plane:publish-issue-digests` | Group due mail by recipient and work item. The user’s hourly and daily preferences use UTC boundaries. |
| Every 5 minutes | `plane:automate-issues intake` | Return due, visible snoozed intakes to pending. The snooze date represents midnight in the project’s timezone. |
| 00:00 | `plane:prune-trash` | Collect expired soft-deleted records. Queue removal of owned objects after database removal. |
| 01:00 | `plane:automate-issues projects` | Evaluate the project’s close and archive policies. |
| 01:30 and 03:45 | `plane:prune-history exports` | Remove expired export downloads. The reference defines two daily entries for this job. |
| 02:00 | `plane:prune-history uploads` | Mark unfinished uploads older than `UNUPLOADED_ASSET_DELETE_DAYS` (default 7) for removal. |
| 02:30 | `plane:prune-history api` | Expire API logs after `API_ACTIVITY_LOG_RETENTION_DAYS` (default 14). |
| 02:45 | `plane:prune-history email` | Expire sent email logs after `EMAIL_LOG_RETENTION_DAYS` (default 7). Keep unsent records. |
| 03:00 | `plane:prune-history pages` | Keep the 20 newest versions of each Plane document. |
| 03:15 | `plane:prune-history descriptions` | Keep the 20 newest description versions per work item. |
| 03:30 | `plane:prune-history webhooks` | Expire webhook attempt logs after `WEBHOOK_LOG_RETENTION_DAYS` (default 14). |

`php artisan schedule:list` shows the registered commands. Supported persisted Beat entries override the default entry with the same name. The scheduler reads enabled state, crontab timezone, intervals, clocked one-offs, start and expiry times, and records successful runs. A stored task must map to a known command with empty arguments. Solar schedules, fractional-second intervals, arbitrary Celery task names and custom arguments need an operator disposition before cutover. An enabled unsupported row writes its ID to the application log. Drain the outgoing worker and its delayed messages before handing over authority. [Schedule mapping](../../app/Maintenance/StoredSchedules.php) · [Restored-clock execution test](../../tests/Feature/Rewrite/StoredSchedulesTest.php) · [Issue automation tests](../../tests/Feature/Rewrite/IssueAutomationTest.php)

Backtask work-item and Wiki trash display the recovery deadline. Recovery remains available at the exact deadline. One second later the restore endpoint returns HTTP 410, including when the scheduled collector has yet to run. `HARD_DELETE_AFTER_DAYS` defaults to 60. `plane:prune-trash --dry-run` counts eligible roots without changing storage. The collector applies the archived Django foreign-key rules to 92 soft-deletable tables plus native Wiki pages and attachments. A child with its own open recovery window or an unknown foreign-key dependency defers collection. Live subissues keep their identities when their expired parent disappears. The worker checks remaining object references before removing physical bytes. [Archived deletion rules](../../database/baseline/deletion-rules.json) · [Collection and boundary tests](../../tests/Feature/Rewrite/TrashRetentionTest.php) · [History retention](../../tests/Feature/Rewrite/HistoryRetentionTest.php)

## Operator commands

| Retained Django command | Native entry point or local equivalent |
| --- | --- |
| `changepassword`, `reset_password` | `plane:reset-password EMAIL` prompts privately for a new password and revokes sessions derived from the old verifier. |
| `createsuperuser` | `plane:create-superuser EMAIL USERNAME` creates a password-protected staff/superuser account for the retained Django tools. Native instance access requires a separate instance membership. |
| `activate_user` | `plane:manage-access activate EMAIL` activates an existing account. Its prior invalid password, if any, still requires a reset. |
| `reactivate_workspace_member` | `plane:manage-access workspace EMAIL --workspace=SLUG` restores the existing workspace role. Project memberships retain their own active state. |
| `create_project_member` | `plane:manage-access project EMAIL --workspace=SLUG --project=UUID --role=5` adds or reactivates an existing active workspace member. Roles 5, 15 and 20 mean guest, member and administrator. The normal role ceiling and last-administrator checks apply. |
| `create_instance_admin` | `plane:manage-access instance-admin EMAIL` grants an active account the administrator role on an installation whose setup is complete. Initial setup uses God Mode. |
| `update_deleted_workspace_slug` | `plane:release-workspace-slug SLUG --dry-run` previews the historical slug suffixed with the deletion epoch. Omit `--dry-run` to apply. |
| `create_dummy_data` | `plane:demo-workspace SLUG OWNER --name=Training --member=EMAIL --project='{"issues":12,"cycles":2,"modules":1,"pages":3,"intakes":2}'`. Repeat `--project` with separate counts and `--member` for additional existing accounts. It creates a new workspace and commits the entire sample together. |
| `sync_issue_version`, `sync_issue_description_version` | `plane:backfill-issue-versions snapshots` or `descriptions`. Omit the kind for both. `--workspace=SLUG` restricts the repair. `--batch=100` controls cursor reads. Each committed issue can survive an interruption and a second invocation skips its existing versions. |
| `copy_issue_comment_to_description` | `plane:backfill-comment-descriptions` copies original rich content into missing description relations. |
| `fix_duplicate_sequences` | `plane:repair-issue-sequences SLUG PROJECT-123 --dry-run` previews repair. Omit `--dry-run` to apply it. Native writes, imports and project moves share the numbering rule. |
| `test_email` | `plane:test-email EMAIL` sends one test message using Admin’s current SMTP configuration. A confirmed relay acceptance returns success. |
| `clear_cache` | `cache:clear` clears the configured application cache. |
| `makemigrations` | Use `make:migration` and the reviewed database checkpoint artifacts for native changes. Changes to the retained Django reference follow its original migration and lockfile process. |
| `wait_for_db`, `wait_for_migrations` | `plane:database-preflight`, `migrate --seed` and managed startup check connectivity, installed migrations and required queue and lock tables before workers accept work. |
| `configure_instance`, `register_instance` | `migrate --seed` installs the local instance and fills missing configuration rows. Existing settings are preserved. The local release version comes from the packaged application. The retained registration command’s remote latest-release lookup requires a network connection. |
| `create_bucket`, `update_bucket` | Local storage creates private directories on demand. A deployment choosing S3 provisions its own bucket and permissions. The old `update_bucket` command included anonymous access to listed objects. Keeping the bucket private allows Plane’s membership checks to control direct downloads. |

[Operator role and slug checks](../../tests/Feature/Rewrite/OperatorMaintenanceTest.php) · [Demo workspace and subsequent normal issue creation](../../tests/Feature/Rewrite/DemoWorkspaceTest.php) · [Legacy repair coverage](../../tests/Feature/Rewrite/LegacyRepairTest.php) · [Version backfill](../../tests/Feature/Rewrite/IssueBackfillTest.php) · [Certificate-verified SMTP acceptance](../../tests/Runtime/smtp_command.py)

## Reference task dispositions

The table uses the function names from `operations.csv`. Worker names, queue payloads and timing are native implementation details. Replaying serialized Python tasks requires the retained Celery environment.

| Reference functions | Native producer or outcome |
| --- | --- |
| `analytic_export_task`, `export_analytics_to_csv_email` | A workspace analytics request queues a scoped CSV attachment through `MailAnalyticReport`. The retained helper that accepts arbitrary preassembled CSV rows has no direct source producer. |
| `delete_api_logs`, `delete_email_notification_logs`, `delete_page_versions`, `delete_issue_description_versions`, `delete_webhook_logs` | The five `prune-history` categories above apply retention or keep the latest versions. |
| `copy_s3_objects_of_description_and_assets` | Duplicating a page rechecks project visibility, copies its owned attachments through the configured disk and remaps the document references. |
| `soft_delete_related_objects`, `hard_delete` | Entity-specific transactional retirement handles issue/project deletion. Daily collection uses the frozen reference relation definitions and native extensions described above. |
| `create_dummy_data`, `workspace_seed` | The explicit demo command builds the requested project sizes. Normal Web workspace creation instead enqueues `SeedWorkspace` with its reference starter graph. |
| `stack_email_notification`, `send_email_notification`, `notifications` | The inbox and digest producers record eligible recipients. The scheduler groups pending logs and the digest queue submits the email. |
| `issue_export_task`, `delete_old_s3_link` | `GenerateIssueExport` produces private files. `ExportFiles` checks current access and the scheduled sweeps retire expired files. |
| `delete_unuploaded_file_asset`, `get_asset_object_metadata` | Asset completion records actual stored content metadata. The stale-upload sweep handles abandoned intents. |
| `forgot_password`, `magic_link`, `user_activation_email`, `user_deactivation_email`, `send_email_update_magic_code`, `send_email_update_confirmation` | Identity actions commit the corresponding auth-mail intent and the worker delivers to the current eligible recipient. |
| `issue_activity`, `archive_and_close_old_issues`, `unsnooze_expired_intake_issues` | Normal mutations record history. The scheduled project policies and intake-date sweep use the same persisted issue and activity tables. |
| `sync_issue_description_version`, `schedule_issue_description_version`, `issue_description_version_task`, `issue_task`, `sync_issue_version`, `schedule_issue_version` | Normal content mutations save current versions. `plane:backfill-issue-versions` fills missing versions under lock using bounded batches. The retained `issue_task` comparison helper has no direct producer. |
| `process_logs` | Authenticated external v1 requests enqueue the final status and redacted request/response data under a stable token fingerprint. |
| `page_transaction`, `track_page_version` | Native page transaction and document edit endpoints commit document projections, versions and actor ownership. |
| `project_add_user_email`, `project_invitation`, `workspace_invitation` | The membership publisher and worker process persisted admission and invitation intents. |
| `recent_visited_task` | `RecentVisits` records the visited entity scoped to the actor and workspace. |
| `send_webhook_deactivation_email`, `webhook_send_task`, `webhook_activity`, `model_activity` | Subscribed mutations snapshot a scoped event for a worker to sign and deliver. Repeated failure deactivates the subscription and queues its notice. |
| `crawl_work_item_link_title` | Saving a new link or changing its URL queues `ReadIssueLink`. The worker collects HTML title and favicon metadata with deadline and byte limits, revalidates each redirect and skips superseded or removed links. User-entered titles have priority. |

[CSV export](../../tests/Feature/Rewrite/AnalyticReportsTest.php) · [Page duplication](../../tests/Feature/Rewrite/PageDuplicateTest.php) · [Link preview worker](../../tests/Feature/Rewrite/IssueLinkPreviewTest.php) · [API activity log](../../tests/Feature/Rewrite/ExternalApiLogTest.php) · [Managed worker and receiver acceptance](../../tests/Runtime/serve_acceptance.py)
