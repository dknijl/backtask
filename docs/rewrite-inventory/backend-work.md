# Laravel backend work packages

Historical rewrite record. Source paths and comparison commands refer to the [archived checkout](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/docs/rewrite-inventory/backend-work.md). Current installation and verification instructions are in the [local guide](local.md).


Choose a ticket by its `work_package` column in [backend.csv](backend.csv). Each of the 527 rows belongs to exactly one ticket. The first five columns preserve the observed registration, method or table, source and wave. Duplicate patterns, optional endpoints and temporary pilot routes have separate rows. A row for a model also covers existing data with no mounted CRUD route. Filter on the ticket to get the full list of source files and routes. The examples below identify particularly important contracts within that list.

## How to run and close a ticket

Use these shell functions at the repository root. Run `./setup.sh` on the isolated reference checkout before starting Compose. The reference suite exercises the Django application with its test services. The pilot suite uses the locked Composer development dependencies in `apps/laravel`. Each ticket creates the **named candidate test** under the promoted root project. Run it against a disposable PostgreSQL database with migrations applied. The reference and pilot entry points exist in this checkout. The candidate test names are planned deliverables. [Reference test setup](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/tests/RUNNING_TESTS.md) · [Pilot PHPUnit configuration](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/laravel/phpunit.xml)

```sh
ref() {
  docker compose -f docker-compose-test.yml run --rm --build api-tests pytest "$@"
}
pilot() {
  (cd apps/laravel && vendor/bin/phpunit "tests/${1}Test.php")
}
candidate() {
  vendor/bin/phpunit "tests/Feature/Rewrite/${1}Test.php"
}
```

For each ticket, capture the reference HTTP request, status, headers, response, committed database changes and queued effects for each supported action. Exercise anonymous, disabled, guest, member, project admin, workspace admin and instance administrator where applicable. Repeat across two tenants and with inactive or soft-deleted memberships. Compare lists, counts and expanded subresources as well as detail endpoints. Run the candidate against equivalent fixtures. When updating the ledger, retain the source route, action, target test and evidence for each row. Independently confirm the built Svelte screen and external API client exercise the selected endpoints through real HTTP.

Use three database milestones for each owning ticket. **Adopt** the existing named tables, UUIDs, timestamps, nulls, JSON/binary representations, partial indexes and FK actions on a restored install. Make a fresh Laravel migration chain produce the equivalent supported schema and seeds. **Switch** reads and writes together for the selected operation after fixture comparisons, concurrent requests, retry and rollback tests pass. Producers record intended effects in the same transaction or through an equivalent durable mechanism. **Recover** by exercising the retained release or the tested reverse conversion against a database containing candidate writes. The operator rehearses the overall cutover and final contraction in W8. The account, membership, issue and document owners must supply their specific post-write fixtures. [Application migrations](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/db/migrations) · [Instance migrations](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/license/migrations) · [Pilot migrations](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/laravel/database/migrations)

## W1 · Routing and database adoption

### BE-01 HTTP contracts, schema adoption and service routes

Depends on: CORE-01

Planned root targets include `routes/service.php` and `app/Console/Commands/AdoptPlaneDatabase.php`.

Create the root router and PostgreSQL adoption migrations. Reserve API and auth namespaces before the Svelte fallback. Move the old private service-root `GET /` JSON probe to the package's configured health probe and keep public `/` for Web. Transfer `robots.txt`, `/api/timezones/` and pilot health consumers. Preserve optional schema, Swagger and ReDoc routes when enabled. Retire the seven Django Debug Toolbar registration records with a development replacement/disposition and a production absence test. Check method negotiation, URL converters, slash behavior, proxy/CORS headers, unknown-route responses and API vs HTML content types. [Django URL configuration](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/urls.py) · [Service root](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/web/views.py)

Fingerprint a migrated fresh reference and each supported restored version with PostgreSQL catalogs and the Django migration graph. Verify data migrations and migration history, including Django auth/contenttypes, both user through tables, ordinary and partial indexes, sequences, extensions, installed Beat tables and the pilot migration ledger. Validate before marking baselines applied. An unrecognized fingerprint must yield an actionable, read-only preflight result. Test restart after interrupted additive migration and backfill, with old and new binaries each reading compatible data. The operations lane owns job payloads, installed schedules and packaging.

Run `ref plane/tests/unit/db/test_migrations_lockfile.py` and `candidate RoutingAndDatabase`. Use a production-configured process and a dev-configured process to test optional routes. Compare normalized schema dumps and baseline seed keys after a fresh migration, a second migration and adoption of a restored copy.

## W2 · Identity, instance administration and API clients

### BE-02 First administrator, instance, settings and Admin API

Depends on: BE-01

Planned root targets include `routes/instance.php` and `app/Instance/FirstAdmin.php`.

Move all 15 `/api/instances/` registrations and the three public pilot Admin registrations into the root app. Use an independent Admin guard for `admins/me/`, `admins/session/`, role administration and configuration changes. Return the public instance information with its existing field allowlist. Reuse the pilot's Admin credential/session checks in process and retire `/internal/auth/admin-session`. Port first-admin signup, signup-screen state, workspace listing/creation, slug validation, SMTP test and email-feature disable. Adopt `instances`, `instance_admins`, `instance_configurations` and `changelogs`. Preserve encrypted values using the existing key derivation and configuration precedence. Round-trip a saved secret on a restored fixture. The current protected configuration serializer returns decrypted values to instance admins. Verify the Admin form can read/update the value, role checks precede cache reads and the public instance response and logs omit it. [Admin endpoints](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/license/api/views/admin.py) · [Configuration and SMTP](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/license/api/views/configuration.py) · [Encryption](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/license/utils/encryption.py)

Build the minimum account/profile and workspace-membership insert actions needed by first setup within this ticket, then reuse them in BE-03 and BE-07. Serialize concurrent first-admin submissions. Commit the user, profile, admin role and setup state together. An operator with SMTP unset must be able to bootstrap, sign out and sign back in. Exercise wrong roles, deactivation, credential changes, session expiry, distinct Admin/member cookies and an existing instance that must retain its current admins. Run `pilot AdminSession`, `ref plane/tests/contract/app/test_laravel_admin_auth_app.py` and `candidate InstanceAdministration`.

### BE-03 Member accounts, credentials and browser sessions

Depends on: BE-02

Planned root targets include `routes/member.php` and `app/Identity/MemberSessions.php`.

Replace the Web/Space password forms, email-check, CSRF, sign-out, set/change password, `/api/users/session/`, current-user profile and instance-admin indicator with native Laravel controllers. Share password verification, credential writing and session revocation with operator commands. Replace the eight assigned private credential/session endpoints with calls inside the application. Adopt users, profiles, devices, device sessions, historical sessions, and both user auth through tables. Map existing login-eligible/ineligible states and unusable markers. Inventory password **schemes and parameters** without copying passwords or hashes to logs. Restore and verify supported hashes, handle unavailable schemes such as scrypt before cutover and keep new credentials readable throughout the rollback window. [Current login and activation](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/authentication/adapter/base.py) · [Pilot credential verification](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/laravel/app/Auth/DjangoPassword.php) · [Pilot member sessions](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/laravel/app/Auth/MemberSession.php)

Preserve the form-token JSON key, regular form bodies, browser CSRF/origin checks, safe return path, per-surface redirects and throttling. Distinguish eligible preprovisioned accounts from explicitly deactivated users and bots. Bind changes to the current authenticated actor and credential version. Commit user/profile/activation changes together. Deactivation and role loss must invalidate stale access even with a cached session. Provide and test the operator's offline password reset. Decide session carryover per supported release and document re-login when a legacy cookie is invalid. Run `pilot DjangoPassword`, `pilot MemberSession`, `ref plane/tests/contract/app/test_laravel_credential_writes.py plane/tests/contract/app/test_session_origin_check_app.py` and `candidate MemberIdentity`. Include both surfaces, concurrent password changes, a revoked cookie and a request trace with no bridge hop.

### BE-04 Magic sign-in, password recovery and email changes

Depends on: BE-03

Planned root targets include `routes/member.php` and `app/Identity/AccountChallenges.php`.

Move the Web and Space magic-generate/sign-in/sign-up and forgot/reset views, and the signed-in email-change routes, into root Laravel. Move the pilot issue/check/consume/dispatch actions into the owning request and job transactions. Preserve reset links with `<uidb64>/<token>/`, one-hour reset lifetime, throttle/attempt budgets and the configured SMTP/feature and signup rules. Bind each proof to its purpose and current account identity. Limit authenticated email changes to the session owner. Hash challenge material and redact proofs from request logs and audit data. [Web recovery views](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/authentication/views/app/password_management.py) · [Pilot reset lifecycle](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/laravel/app/Http/PasswordRecoveryController.php) · [Email change](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/laravel/app/Http/EmailChangeController.php)

Lock the affected account and challenge on consume. A replay after two simultaneous submissions must leave one committed change. Test reissue after queue failure, newer challenges superseding older ones, wrong attempts, expiry, credential/email changes, session invalidation and deliberately reissued legacy links. W2 requires a real local mail worker and SMTP sink from the core/operations lane. Run `pilot PasswordRecovery`, `pilot MagicCode`, `ref plane/tests/contract/app/test_user_email_change_app.py` and `candidate AccountChallenges`. Follow links from captured mail through each actual form.

### BE-05 OAuth and linked accounts

Depends on: BE-03

Planned root targets include `routes/member.php` and `app/Identity/ProviderAccounts.php`.

Implement the 16 Web and Space start/callback routes for Google, GitHub, GitLab and Gitea, plus the account listing/deletion API, with Laravel owning both provider exchange and local account linking. Import `accounts` and `social_login_connections`, including existing self-hosted provider identities. Remove the two internal OAuth HTTP routes when the Web/Space callers use in-process actions. Preserve issuer/base URL, OAuth state bound to the initiating browser/surface, registered callback URL, enabled-provider checks and safe return path. [Existing provider identity handoff](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/authentication/laravel_oauth.py) · [Provider protocol implementation](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/laravel/app/Auth/OAuthProvider.php)

Use the provider identity and verified email rules from the adapters. Lock existing user/account links and handle a concurrent first signup with the same email. Reject mismatched subject/issuer and account reassignment. Preserve signup/invitation eligibility. Verify a member can list or remove only their own account links. Capture denied consent, absent/unverified provider email, replayed state, disabled provider, hostname override and successful callbacks without logging tokens or client secrets. Run `pilot OAuth`, `ref plane/tests/contract/app/test_oauth_callback_state_app.py plane/tests/contract/app/test_gitea_next_path_app.py` and `candidate FederatedIdentity`. Use local doubles in CI and the release plan's provider acceptance environments for final qualification.

### BE-06 Personal access tokens and the v1 contract

Depends on: BE-03

Planned root targets include `routes/api-v1.php` and `app/Http/Middleware/AuthenticateApiKey.php`.

Port token create/list/detail/update/revoke and `GET /api/v1/users/me/`. Supply reusable v1 authentication and response middleware for BE-07–15. Preserve `X-Api-Key`, active/expired flags, the current owner, `last_used`, applicable rate-limit headers and the distinction between API and interactive guards. Adopt `api_tokens` and `api_activity_logs`. Existing client keys must remain usable across upgrade without exposure in list responses, logs or stored request headers. Retain the reference behavior for human and bot tokens. Honor per-endpoint workspace and project role checks once an actor has authenticated. [Token check](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/api/middleware/api_authentication.py) · [v1 response and field handling](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/api/views/base.py) · [Token model](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/db/models/api.py)

Build contract fixtures for pagination cursors, `fields` and `expand`, malformed JSON, trailing slashes, rate limiting and errors. Use these fixtures for each v1 family. Test restored credentials and concurrent revocation/use, token creation and audit redaction. Run `ref plane/tests/contract/app/test_api_token.py plane/tests/contract/api/test_authentication.py` and `candidate ApiCredentials`.

## W3 · Tenants, membership and personal workspace data

### BE-07 Workspaces, member roles and invitations

Depends on: BE-03, BE-06

Planned root targets include `routes/workspaces.php` and `app/Workspaces/WorkspaceMembership.php`.

Move workspace create/list/update, slug check, roles, personal workspace list, workspace membership/leave, invitation management and the v1 workspace member/invitation variants into Laravel. Adopt workspaces, members, invites and teams. Share the workspace-create action with instance administration and the verified-email invite-claim action with signup/OAuth. Keep existing invite IDs and link targets. Map format-suffixed v1 invite routes and the API-root routes generated by the invite router. Preserve its precedence where the sticky router later registers the same patterns. [Workspace views](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/workspace) · [v1 router order](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/api/urls/__init__.py) · [Workspace uniqueness constraints](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/db/models/workspace.py)

Build active workspace role checks with the persisted values 20, 15 and 5. Apply row visibility to counts, roster fields and writes before cache lookup. Protect administrative fields and preserve the last-admin/leave rules actually observed for each action. Group workspace and owner membership creation. Lock membership/invitation transitions so two join requests cannot create duplicate active rows or send two notices. Capture the original email, account verification and existing membership status in acceptance fixtures. Run `ref plane/tests/contract/app/test_workspace_invitation_verified_email_app.py plane/tests/contract/app/test_workspace_member_mass_assignment_app.py` and `candidate WorkspaceMembership`. Reopen an existing invitation link after switching the authority.

### BE-08 Projects, membership and identifiers

Depends on: BE-07

Planned root targets include `routes/projects.php` and `app/Projects/ProjectMembership.php`.

Implement project creation, roster and member preferences, lead, self-join, invitation, project roles, identifier management, archive, favorites and Web/v1 detail, lite and summary resources. Own the workspace-level project roster route too. Adopt projects, identifiers, member/invite rows and per-user project properties. Preserve identifier lookups across rename and soft deletion according to the reference. Use the shared role policy with an active project membership for project-scoped decisions. Keep secrets such as project invitation tokens out of list serializers. [Project actions and seed creation](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/project/base.py) · [Invitation and join](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/project/invite.py) · [Project permission rules](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/permissions/base.py)

Commit project creation with creator/lead membership and required initial state rows. Create the minimal state/intake seed action here for later BE-10 and BE-14 reuse. Dispatch history and webhook events after successful persistence. Test creator removed from membership, unrelated workspace admin, guest roster, inactive membership, self-join role bounds and project archive/unarchive. Verify failed setup leaves no partially usable project. Run `ref plane/tests/contract/app/test_creator_project_membership_app.py plane/tests/contract/app/test_project_invitation_token_not_listed_app.py plane/tests/contract/api/test_project_guest_and_summary_scope.py` and `candidate ProjectMembership`.

### BE-09 Onboarding, settings, dashboard and stickies

Depends on: BE-08

Planned root targets include `routes/workspaces.php` and `app/Workspaces/PersonalWorkspaceData.php`.

Port Web settings, onboard/tour markers, workspace home/dashboard and activity graphs, last visited workspace, member profile, personal sidebar and home preferences, quick links, recents, themes, favorites and Web/v1 stickies. Adopt the assigned preference/link/favorite/sticky tables and their JSON defaults. Preserve null, empty-object and absent-key behavior on partial updates. Validate the target entity of polymorphic favorites/recents under the caller's current workspace and project access. Return guest-safe profile fields. Cover the sticky router's duplicate root and format registration with the BE-07 precedence fixture. [User and workspace views](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/workspace/user.py) · [v1 sticky router](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/api/urls/sticky.py) · [Favorite target checks](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/workspace/favorite.py)

Key preference writes by owner, workspace and preference key. Concurrent edits to different keys must persist both. Bind a sticky or quick link to its correct owner and tenant across list and detail. Where dashboard graphs read work items, use restored issue/state data in W3 and repeat with BE-11 writes in W4. The rich-text sticky screen is exercised with the W5 editor. Run `ref plane/tests/contract/app/test_workspace_user_preference_app.py plane/tests/contract/app/test_favorite_entity_scope_app.py plane/tests/contract/app/test_user_activity_recents_scope_app.py` and `candidate WorkspacePersonalData`.

## W4 · Work items, planning and API aliases

### BE-10 States, labels, types and estimates

Depends on: BE-08

Planned root targets include `routes/projects.php` and `app/Projects/WorkItemTaxonomy.php`.

Implement project states including default and triage, project/workspace label and estimate lists, bulk label creation, estimate points and v1 label/state resources. Adopt states, labels, issue types, project issue types, estimates and points including parent/level fields, numeric values, colors, archived/deleted values and conditional uniqueness. Match project creation's seeded states. Give issue creation a project-scoped resolver for writable label, type, state and estimate IDs. [State actions](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/state/base.py) · [Estimate operations](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/estimate/base.py) · [Type placement and uniqueness](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/db/models/issue_type.py)

Serialize competing default-state changes. Validate all rows of a bulk request before committing, capture actual partial-result contracts where applicable and test them explicitly. Workspace aggregate routes must restrict contributing projects to those visible to the caller. Run `ref plane/tests/contract/app/test_state_admin_scope_app.py plane/tests/contract/api/test_points_estimate_numeric.py plane/tests/contract/api/test_labels.py` and `candidate ProjectTaxonomy`. Include restricted roles, cross-project IDs and existing numeric estimates used by issue serializers.

### BE-11 Work items, drafts, views and v1 aliases

Depends on: BE-09, BE-10

Planned root targets include `routes/work-items.php` and `app/WorkItems/CreateWorkItem.php`.

Implement item lists, detail/preview, parent and sub-issue, properties, dates, metadata, archives, bulk actions, deleted items, workspace and project views, filtered lists, personal issue lists, draft conversion and project-identifier/sequence lookup. Serve both v1 `issues` and `work-items` aliases, including v1 search. BE-17 owns the separate Web search endpoints. Preserve differences between the general and issue-specific model managers, cursor ordering, filtering, grouping, expandable fields and response shape. Adopt the ten assigned tables, including all four draft link tables. [Issue creation and sequence allocation](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/db/models/issue.py) · [Draft conversion](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/workspace/draft.py) · [View queries](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/view/base.py) · [Pagination](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/utils/paginator.py)

Allocate the next issue sequence using the project's transaction lock and the restored `issue_sequences` high-water mark. Commit issue, sequence and validated assignee/label links together. Preserve state-derived completion timestamps and ordering. Ensure two callers converting one draft cannot publish two items. Reject foreign tenant/project references and prevent a restricted guest from discovering another creator's items in a summary, count or sub-issue. Run `ref plane/tests/contract/app/test_draft_to_issue_owner_scope_app.py plane/tests/contract/app/test_guest_sub_issues_scope_app.py plane/tests/contract/api/test_issue_read_only_fields.py` and `candidate WorkItems`. Create concurrently on two connections, induce a rollback, fetch the committed ID through both aliases and round-trip a saved legacy filter.

### BE-12 Item activity, links, comments and subscriptions

Depends on: BE-11

Planned root targets include `routes/work-items.php` and `app/WorkItems/ItemActivity.php`.

Implement issue/comment reactions, subscriptions, links, relations, history and issue-level versions, including v1 issue/work-item comments, links, relations and activity aliases. Adopt links, relation/blocker/mention rows, comments, reactions, subscribers, activities and issue versions. BE-16 handles description-version documents. Preserve reverse relation meanings, original actor, timestamps and subscribers through upgrades. Apply the parent issue's guest/creator policy to each subresource before returning the response. [Nested issue handlers](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/issue) · [v1 resources](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/api/views/issue.py) · [Activity production](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/bgtasks/issue_activities_task.py)

Reject an otherwise valid related issue, actor or comment belonging to another project. Commit both sides of a relation mutation where required. Ensure a committed event can be retried without duplicating activity/notification records. Test optimistic UI retries for reactions/subscriptions, deleted issues and safe rich-text serialization. Run `ref plane/tests/contract/app/test_guest_issue_links_subscribers_app.py plane/tests/contract/api/test_work_item_link_relation_project_scope.py plane/tests/contract/app/test_issue_history_app.py` and `candidate ItemCollaboration`. Compare history before and after a real worker processes the mutation.

### BE-13 Cycles and modules

Depends on: BE-11

Planned root targets include `routes/planning.php` and `app/Planning/CycleAndModuleMembership.php`.

Port cycle/module list, lite, detail, progress/analytics, archive/restore, project/workspace aggregate views, user properties and favorites. Move cycle date checks/transfers, module links and module/issue assignments with the browser and v1 aliases. Adopt the eight cycle/module tables including per-user properties, membership and links. Retain dates, sort order, state buckets and archived membership history. Respect the active URL project's scope for both operands of an assignment or transfer. [Cycle actions](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/cycle) · [Module actions](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/module) · [v1 module lists and counts](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/api/views/module.py)

Move assignments and their history atomically. Test concurrent/repeated transfer from the same source, archiving during transfer, duplicate link requests and workspace lists containing two projects with different memberships. Compare module state counts, cycle progress, cursor lists and timezone boundaries using the same fixture. Run `ref plane/tests/contract/api/test_module_state_counts.py plane/tests/contract/api/test_cycle_issue_project_scope.py plane/tests/contract/app/test_workspace_cycles_modules_project_scope_app.py` and `candidate PlanningCollections`.

### BE-14 Intake and legacy inbox routes

Depends on: BE-10, BE-11

Planned root targets include `routes/planning.php` and `app/Intake/DecideSubmission.php`.

Port intake settings, queue, intake-issue decisions and v1 intake endpoints. Route the older `inboxes/` and `inbox-issues/` names to their compatible actions. Adopt `intakes` and `intake_issues` while preserving status, source, snooze, duplicate references and the linked issue. Use the project's seeded triage-state action and the role checks for a saved decision. BE-16 owns intake description versions and BE-21 handles the published submission. [Browser intake](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/intake/base.py) · [v1 intake](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/api/views/intake.py) · [Snooze schedule](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/bgtasks/issue_automation_task.py)

Validate `duplicate_to` and related issue/project scope. Commit a status transition and the linked issue write together and claim the associated job only after success. Use two connections for a simultaneous human decision and scheduled unsnooze. Verify repeated decisions cannot duplicate items or history. Test which immutable fields survive PATCH. Run `ref plane/tests/contract/api/test_intake_issue_update_role.py plane/tests/contract/app/test_intake_duplicate_to_scope_app.py plane/tests/unit/bg_tasks/test_unsnooze_expired_intake_issues.py` and `candidate ProjectIntake`.

## W5 · Files, documents and collaboration

### BE-15 Object storage, file assets and attachments

Depends on: BE-08, BE-11, BE-12

Planned root targets include `routes/files.php` and `app/Files/FileAssets.php`.

Implement legacy user/workspace file-asset URLs, v2 upload/check/finalize/bulk/restore/duplicate/download, static assets, v1 user/server/workspace uploads and both work-item attachment aliases. Adopt `file_assets` and `issue_attachments` with their original object keys and entity associations. Decide the two framework-generated `/storage/{path}` method registrations against local-disk needs. Permit only the intended signed and scoped disk operations. Test that the browser catch-all cannot expose private object bytes. [v2 asset handling](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/asset/v2.py) · [Generic entity binding](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/db/models/asset.py) · [Object duplication](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/bgtasks/copy_s3_object.py)

Preserve multipart/presigned form fields, size limits, upload-completion state, signed download behavior, disposition and missing-object errors. Separate uploaded bytes from committed metadata so interrupted upload/copy can be reconciled or retried. Scope all links, restore and bulk changes to the actual workspace/project/entity/owner. Include the multi-project and private-page policy from BE-16 when enabling page assets. Compare object length/hash on both local disk and S3-compatible storage after restore, duplicate and rollback. Run `ref plane/tests/contract/app/test_legacy_upload_validation_app.py plane/tests/contract/app/test_guest_asset_download_scope_app.py plane/tests/contract/api/test_generic_asset_project_scope.py` and `candidate FileAssets`. Use real storage for upload/download and an aborted copy.

The local Laravel router now reaches all 52 BE-15 method/path combinations whose resolved original handlers accept their URL arguments. The other 22 inventory probes pair collection methods with detail URLs or omit a required key. For example, the original legacy issue attachment detail accepts DELETE, and both GET and POST take collection arguments only. The legacy workspace UUID/key URL explicitly disallows POST with HTTP 405 in the original. The candidate rejects unsupported methods with 405. Django's retained tests include 45 passing checks across legacy upload ownership, MIME and size, generic project binding and cross-project permissions. [Django route classification](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/tests/rewrite/reference_methods.py) · [Original explicit 405 contract](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/tests/contract/app/test_file_asset_legacy_route_app.py)

The native real HTTP test posts a multipart file, obtains its bytes from the signed legacy key, deletes and restores it, copies it to an issue and removes the copy. It also exercises a v1 work-item attachment URL and checks that revoking the token invalidates the signed download. Run `PLANE_TEST_SUITE=assets node tests/frontend/browser/sqlite.mjs`. The native database suites also exercise both v1 user-upload variants, external-ID conflicts, missing upload bytes and project membership revocation. These new copy and restore checks used a local file store. S3-compatible storage has a separate release probe for upload, byte retrieval and revocation. The private disk has no public arbitrary-path mapping. [Legacy HTTP acceptance](../../tests/frontend/browser/legacy-assets.mjs) · [Key-authenticated assets](../../tests/Feature/Rewrite/ExternalAssetTest.php) · [S3 release probe](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/tests/rewrite/release_storage.php)

### BE-16 Pages, work-item descriptions, versions and Live access

Depends on: BE-12, BE-14, BE-15

Planned root targets include `routes/documents.php` and `app/Documents/PageAccess.php`.

Port project page tree/list, summary, favorite, archive, lock, access, description, duplicate/version endpoints, Web and intake work-item description versions and page live-access. Adopt all eight assigned tables. Preserve existing binary CRDT documents and every stored HTML/JSON/stripped representation, parent/subpage relationships, page links and version history, including old or missing representations. Compose page and asset policies using the primary database. A page can be linked to multiple projects. Check owner, private access, active membership and guest read-only status across all valid links. Preserve distinct `action=view` and `action=edit` response shapes and conceal missing/denied pages with the observed response. [Live access policy](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/page/live.py) · [Page and version storage](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/db/models/page.py)

Coordinate the tested codec, PHP collaboration listener and renderer with the frontend and operations Live packages. Parse fixture documents before promotion. Persist edits, versions and copy receipts across process restarts. Test concurrent edit/restore, reconnect after offline changes and revocation of an already connected editor. Preserve private image access during duplication/download/export. Compare archived/current content and history after a reverse conversion, including commits received from the legacy editor. Run `ref plane/tests/contract/app/test_page_live_access_app.py plane/tests/contract/app/test_page_version_project_scope_app.py plane/tests/contract/app/test_rich_text_sanitization_app.py` and `candidate Documents`. The release proof includes old/new browser pairing and the actual Markdown and PDF output paths. [Document controller](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/live/src/controllers/document.controller.ts) · [PDF controller](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/live/src/controllers/pdf-export.controller.ts)

## W6 · Search, reporting, delivery and integrations

### BE-17 Workspace search, analytics, activity and exports

Depends on: BE-11, BE-12, BE-13, BE-15, BE-16

Planned root targets include `routes/reporting.php` and `app/Reporting/WorkspaceReports.php`.

Implement Web workspace search, entity search, project issue search, own and other-member activity, workspace/project charts and stats, saved analytic views, activity/chart exports and issue-export request/history. Keep v1 work-item search in BE-11. Adopt `analytic_views` and `exporters`. Match date ranges/timezones, grouping, ordering, pagination, archived/deleted inclusion, empty results and serializer/read-model differences. Group and paginate only the authorized project/entity population. Recheck permission for stored or downloadable results and preserve the relevant operator retention/expiry. [Search views](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/search) · [Advanced analytics](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/analytic/advance.py) · [Export history and request](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/exporter/base.py)

Transfer export producers and workers together with the operations lane. Enqueue a durable export paired with its history row, persist status through failure and retry, then validate actual download bytes for each format on the reference. Exercise CSV/XLSX formula handling, malicious filter/order inputs and a user losing project membership before export execution. Compare query plans, bounded pagination and aggregate counts on a representative multi-project fixture. Run `ref plane/tests/contract/app/test_entity_search_project_members_app.py plane/tests/contract/app/test_workspace_analytics_project_scope_app.py plane/tests/unit/bg_tasks/test_export_task_guest_scope.py` and `candidate SearchAndReports`.

### BE-18 Inbox, preferences, transactional mail and digests

Depends on: BE-04, BE-07, BE-12

Planned root targets include `routes/notifications.php` and `app/Notifications/Inbox.php`.

Port notification list/detail, single read/unread/archive/unarchive, bulk/read-count operations and preferences. Adopt `notifications`, `user_notification_preferences` and `email_notification_logs` with existing unread, snooze and delivery state. Integrate the pilot inbox update and mail actions in process and retire `/internal/auth/inbox-state` and `/internal/auth/mail`. Preserve individual and bulk recipient/workspace scoping, filtering and counts. Include the existing auth, account-notice, membership and digest delivery jobs in the ownership switch. Keep the worker and scheduler usable with the browser closed. [Inbox actions](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/notification/base.py) · [Pilot mail and durable delivery](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/laravel/app/Mail) · [Digest source records](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/db/models/notification.py)

Do recipient selection, preference checks and durable receipt creation with the owning mutation. A single recipient must receive the intended event once on normal retries. When SMTP accepted a message and process death obscures the result, keep the uncertain receipt for reconciliation before retry. Test explicit rejection separately. Run with duplicate schedulers, a killed worker and a restored backlog using a captured SMTP receiver. Reconcile counts per recipient before disabling outgoing producers. Run `pilot InboxState`, `pilot MembershipMail`, `pilot IssueDigest`, `ref plane/tests/contract/app/test_account_notice_app.py plane/tests/contract/api/test_issue_notifications.py` and `candidate InboxAndMail`.

### BE-19 Webhooks, optional providers and integration history

Depends on: BE-02, BE-06, BE-12

Planned root targets include `routes/integrations.php` and `app/Integrations/WebhookDelivery.php`.

Port webhook configuration, secret rotation and delivery logs, project/workspace AI endpoints and Unsplash. Preserve event filters, project bindings, delivery headers/signature, subscriber authorization and outbound network controls. Honor enabled-provider settings and credentials for the reference OpenAI, Anthropic and Gemini options. Validate the configured model and provider-specific failure paths with fixtures, then qualify actual enabled integrations in the release environment. Adopt the existing integration, GitHub sync, Slack sync, webhook and importer records. Inventory installed consumers of `importers`, including GitHub/Jira service values, status, API token, imported data and sync IDs. Restore and verify those rows even where this checkout exposes no corresponding import or sync controller. [External providers](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/external/base.py) · [Webhook delivery](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/bgtasks/webhook_task.py) · [Importer schema](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/db/models/importer.py)

Restrict config/secret reads, log access and linked projects by role. Store a durable delivery identity for a committed event, retain backward-compatible signed bytes and test retry/rotation ordering with an independent receiver. Cover disabled integrations/egress, URL resolution and redirect restrictions, response-size bounds, timeout, observed retry/backoff and ambiguous delivery. Run `ref plane/tests/contract/app/test_webhook_secret_key_scope_app.py plane/tests/unit/bg_tasks/test_outbound_response_caps.py` and `candidate Integrations`. Verify restored historical records and the absence of provider keys in responses/logs accessible to ordinary members.

## W7 · Published Space

### BE-20 Publication, public queries and metadata

Depends on: BE-08, BE-10, BE-11, BE-13, BE-14, BE-15

Planned root targets include `routes/space.php` and `app/Space/PublishedBoards.php`.

Port Web project deploy-board administration and the public workspace board/anchor lookups, per-anchor metadata/settings, public work-item lists/detail, states, labels, cycles, modules and members. Adopt `deploy_boards`, `project_deploy_boards` and `project_public_members`. Preserve stable external anchors and any previously stored entity kinds. Keep URL-to-project resolution, board administration and the public read policy distinct. Apply the publication and configured visibility checks to each query before serializing fields or caching. [Web publication](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/app/views/project/base.py) · [Public metadata](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/space/views/meta.py) · [Board data](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/db/models/deploy_board.py)

Bind the publishing user's permission, URL workspace/project and target object in the same write. Invalidate published queries and HTML metadata on unpublish/settings change. Confirm that the anonymous metadata endpoint returns its existing JSON error for an unknown anchor, while the public Space HTML uses generic metadata. Compare anonymous responses for two published projects, a private project, a bogus anchor, a mismatched slug/project and a removed board. Run `ref plane/tests/contract/app/test_deploy_board_admin_only_app.py plane/tests/contract/app/test_space_project_anchor_lookup_app.py plane/tests/contract/app/test_deploy_board_identity_readonly_app.py` and `candidate PublishedBoards`. Fetch HTML without JavaScript to verify title, description, image and indexing directives for each case.

### BE-21 Public interactions, intake and comment assets

Depends on: BE-12, BE-14, BE-15, BE-20

Planned root targets include `routes/space.php` and `app/Space/PublicInteractions.php`.

Port published comment listing and mutation, comment/issue reactions, votes, public intake and the legacy inbox alias, and comment asset upload/finalize/restore/bulk operations. Adopt `issue_votes`, share BE-12's comment/reaction tables, BE-14's intake transitions and BE-15's scoped asset store. Preserve the public actions' actual anonymous/member permissions, per-board capability flags, actor ownership and statuses. Issue/comment/asset IDs must belong to the project resolved by the anchor. Verify the configured intake and ensure a change to board settings takes effect on the next mutation. [Public interactions](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/space/views/issue.py) · [Public intake](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/space/views/intake.py) · [Public comment assets](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/space/views/asset.py)

Commit intake issue and submission together. Test repeat reactions/votes, one actor editing or removing another actor's comment, and cross-board asset mutation/restore with both IDs otherwise valid. Compare side effects and activity counts after a real queue run. Exercise valid anonymous reads and member writes from Space after a Web login and after sign-out. Run `ref plane/tests/contract/app/test_spaces_board_object_scope_app.py plane/tests/contract/app/test_space_asset_comment_scope_app.py plane/tests/contract/app/test_space_asset_mutation_scope_app.py` and `candidate PublicInteractions`.

The native public intake implements the seven dispatchable Space actions. Authenticated visitors can list and submit through both collection aliases. Detail, update and withdrawal use the intake entry UUID. The write transaction checks the live board, project intake feature, selected intake and submitter. A new issue, sequence, activity, versions and intake entry commit together. Withdrawal removes the entry and retains the underlying issue, including work already accepted by the team. In the native publication settings, an administrator can attach the project's default intake. The Space board then links to a submission screen using the original Japanese intake labels. The retained Space React sources expose intake settings but do not provide a comparable submission form. [Public intake controller](../../app/Space/PublicIntakeController.php) · [Space form](../../resources/js/space/PublicIntake.svelte)

The original Django board-scope, publication identity and Space comment-asset suites passed 62 tests on temporary PostgreSQL with Redis. Native SQLite and PostgreSQL both passed the public intake contract including withdrawal, earlier grant revocation, alias routing and independent users. `PLANE_TEST_SUITE=intake node tests/frontend/browser/sqlite.mjs` exercises publication, a non-member's submission, a second account's read-only view, project administrator acceptance and disabling the public intake from three isolated Chrome sessions. [Public intake contract](../../tests/Feature/Rewrite/PublicIntakeTest.php) · [Browser acceptance](../../tests/frontend/browser/public-intake.mjs)
