# Frontend, editor and Live delivery tickets

Historical rewrite record. Source paths and comparison commands refer to the [archived checkout](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/docs/rewrite-inventory/frontend-work.md). Current installation and verification instructions are in the [local guide](local.md).


The frontend lead owns the Svelte UI and browser tests. The backend lead supplies policy-checked Laravel actions, the collaboration protocol and document conversion. The operations lead supplies real worker delivery, storage, process supervision and restore fixtures. A ticket closes when the integrated build passes its acceptance checks on the root Laravel application.

The `work_package` column assigns all 100 [inventory records](frontend.csv). The counts below include 70 Web routes, six Space routes, 13 reference Admin routes, six shipping Admin templates, one Admin error boundary and four Live controllers. The two Admin implementations describe overlapping URLs. Layouts, drawers, keyboard commands, feature switches, and editor variants need coverage beyond the route counts. Join each ticket's writes to the matching methods in the [backend inventory](backend.csv) and producers in the [operations inventory](operations.csv).

## Before assigning screens

In W0, freeze a reference release, route config, uncommitted changes and built assets together. Seed two workspaces with the same-looking project identifiers, public and private projects, a member of both, a member of one, a guest and an instance admin. Include a passwordless member, outstanding invitations, archived issues, large lists, old page binaries and an unpublished board. Run reference and candidate with separate copies of the fixture. Use unique mail recipients and a recording webhook receiver. Capture accessible names, resulting locations, HTTP outcomes, final database state and receipts for side effects. Redact credentials and one-time links from artifacts.

Start each ticket with its CSV rows, follow the route into nested layouts and shared components, and list the distinct actions under each role and feature setting. Associate each test with the ticket, concrete fixture and expected persisted result. A routable page may own no business writes while a dialog owns several. Record the handoff explicitly for tabs that reach into a later wave, such as profile activity, notification preferences and API tokens. The old deployment remains available until the corresponding dependencies and tests pass.

## Ticket specifications

### FE-01 Root build, shells and legacy navigation

**W1 · 12 rows.** Depends on CORE-01 for the root Vite manifest, Laravel route precedence and managed PHP serving. Build Web, Admin and Space entries with root npm, Svelte and strict TypeScript. Move shell responsibilities from the reference route configs and layouts, including navigation, permission loading, route errors, titles, dialog portals and keyboard commands. Reuse the locale client and tokens where independent of React. Inventory `@plane/blocks`, Propel primitives, editor node views and MobX consumers by actual import, including dynamic imports. Replace browser-dependent pieces, retain plain types and utility code, and bundle fonts/icons locally. [Web routes](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/app/routes/core.ts) · [Translation client](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/i18n/src/core/client.ts) · [Shared UI](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/blocks)

**Check.** Generate a deep-link case for each of the 11 redirects and the Web catch-all. Compare the destination, query retention and history behavior per individual reference handler. In particular, preserve `next_path` and `email` on `/sign-in`, and the nested remainder on project settings. Try a missing API path and missing fingerprinted asset with a workspace-like first segment. Verify error status and content type. Test a keyboard-only dialog and dismissal, saved language, first-visit Japanese, English fallback and dark mode under all three prefixes. A clean npm build has no pre-existing pnpm store, workspace symlinks or generated libraries. A fresh PHP process serves the result with Node unavailable.

### FE-02 Web member entry, signup and credential recovery

**W2 · 5 rows.** Depends on CORE-01 and identity's member session, instance policy, provider callbacks, password and one-time challenge operations, plus queued SMTP delivery. Port the native forms currently embedded in React and the decision logic surrounding them. Preserve email-first method selection, password or magic flow, instance-controlled signup/provider availability, emailed reset links, password setup and return navigation. Keep credential values out of URLs and boot JSON. Let the server validate the redirect and privileges. [Existing Svelte forms](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/blocks/src/auth/svelte) · [Web and Space password/magic tests](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/tests/member-auth.browser.test.ts) · [Recovery tests](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/admin-svelte/tests/member-recovery.browser.test.ts)

**Check.** Use real browser form submits, CSRF, cookie rotation and the delivered mail. Cover valid and invalid passwords, expired/reused links, denied registration, provider cancellation and a return to the originally requested protected path. Test a signed-in reload of `/`. Keep account settings and post-login invitation actions in FE-05 and FE-04 respectively.

### FE-03 Instance setup and Admin

**W2 · 20 rows.** Depends on CORE-01, instance installation/locks, independent Admin guard, provider configuration, SMTP, uploads and storage. Move the six SvelteKit templates and the localized error boundary into the root Admin entry. Reconcile each of the 13 reference routes with the shipping implementation. Expand the two dynamic routes into their supported sections and providers. Preserve first-admin creation, workspace list/create, general settings, email, authentication, Google/GitHub/GitLab/Gitea settings, AI and images. [Shipping Admin](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/admin-svelte/src/routes) · [Route matrix](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/admin-svelte/tests/routes.browser.test.ts) · [Guard isolation](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/admin-svelte/tests/laravel-session.browser.test.ts)

**Check.** Bootstrap an empty instance, reject a second first-admin attempt, write and reload representative fields from every section, and verify saved secrets stay masked. Open each deep link directly as an admin and as a member. Revoke or sign out the admin and reload a protected API and a member page in the same browser. Check invalid provider names, retry after a failed load, and stale sessions in a second tab.

### FE-04 Onboarding and invitation handoff

**W3 · 5 rows.** Depends on CORE-01, FE-02, workspace and project membership, onboarding profile mutation and the membership-mail worker. Build creation, onboarding, pending invitations and workspace/project invitation acceptance. Preserve invitations carried through mail fragments, query parameters and the sign-in round trip. [Project invitation browser journey](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/tests/project-invitation.browser.test.ts) · [Invitation URL tests](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/helpers/invitation-link.test.mjs)

**Check.** Use the actual delivered URL in a signed-out browser, finish sign-in, accept and open the joined project. Repeat for workspace invitation, wrong account, expired/revoked token, an existing member and a double click. Check the resulting membership and role from a second client. Confirm first login without a workspace reaches the creation/onboarding path and a returning member reaches their workspace.

### FE-05 Workspace, project and personal settings

**W3 · 13 rows.** Depends on CORE-01, FE-02/04 and workspace/project, profile, preference, archive and entitlement policies. Implement home, project list and archive, workspace and project settings, members, the self-hosted billing surface, workspace member profiles and account tabs. Enumerate tabs in the source, including preferences, security, notifications and API tokens. Obtain the profile activity read and notification preference contracts from reporting/messaging, and key operations from the v1/identity owners before closing the tab. [Account tab implementations](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/components/settings/profile/content/pages) · [Account browser journey](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/tests/account-settings.browser.test.ts)

**Check.** Switch between two workspaces, update a membership role and a workspace slug, archive/restore a project and reopen a deep link. Change language/time zone, reload and verify persistence. Exercise password and confirmed email changes including the old session. Issue and revoke a personal token through the UI and call v1 with it. Compare visible tabs, actionable controls and direct API denial for guest/member/admin.

### FE-06 Work-item lists, detail and drafts

**W4 · 6 rows.** Depends on CORE-01, FE-05, identifier resolution, work-item queries and mutations, attachments, history, issue activity and notification fan-out. Implement project list, archived list/detail, workspace drafts, human-key browsing and the old issue UUID lookup. Cover the action surfaces inside list/detail, including comments, relations, sub-items, attachments and subscriptions. Start the FE-10 rich-text inputs and FE-09 reusable property controls during W4. Their remaining page, socket and settings screens can follow independently. [List consumer](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/components/issues/project-issue-list.tsx) · [Detail consumers](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/components/issues/issue-detail) · [List location tests](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/helpers/project-issue-list-location.test.mjs)

**Check.** Create a draft, publish, edit and archive/restore it. Open the old UUID URL, verify the human-key destination for the correct project and the unresolved-item state. Navigate list → peek → detail → Back while filters persist. Capture pagination boundaries and all enabled list, board, calendar, Gantt and spreadsheet behaviors. Compare drag and keyboard alternatives, failed optimistic update recovery, and affected list counts after a second user writes.

### FE-07 Cycles and modules

**W4 · 9 rows.** Depends on CORE-01, FE-05/06, cycle/module membership, archive, analytics reads and project feature controls. Cover the active-cycles page, both list/detail families, archive lists and two feature settings. Include favorites, grouping and timeline interactions offered on the reference release. [Cycle clients](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/services/src/cycle) · [Module clients](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/services/src/module)

**Check.** Add and move issues between planning groups, change dates, inspect details and progress, then archive and restore. Confirm a second member and a refreshed work-item detail see the same membership and counts. Toggle each feature, follow a saved link and compare behavior for authorized and guest users.

### FE-08 Workspace and project views

**W4 · 5 rows.** Depends on CORE-01, FE-05/06 and project/workspace view, favorite, filter and permission APIs. Port both list/detail pairs and the views feature switch. Preserve workspace-wide scope, project scope, built-in views, saved grouping/order and browser query state. [Workspace view client](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/services/src/workspace/view.service.ts) · [Project view client](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/services/src/project/view.service.ts)

**Check.** Create a filtered view over a seeded mix of projects, save and reopen the shared URL in another browser. Verify order, grouping, pagination and permitted results. Edit/delete the view and test invalid and inaccessible IDs. Repeat at project scope and after disabling the feature.

### FE-09 Intake and project property configuration

**W4 · 5 rows.** Depends on CORE-01, FE-05, the work-item mutation contract shared with FE-06, intake processing, state, label and estimate APIs, and scheduled intake unsnoozing. Deliver the intake list/detail interactions, intake feature setting and three project property settings. Match existing inbox/intake aliases at the backend. [Intake clients](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/services/src/intake) · [Property selection tests](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/blocks/src/property-select)

**Check.** Submit an intake item, triage, snooze and observe it return after the real scheduler runs. Exercise state, label and estimate changes from configuration through the issue editor and saved view filters. Test another project's properties, disabled intake and rejected writes with the original selection restored.

### FE-10 Pages, stickies and shared editor

**W5 · 4 rows.** Depends on CORE-01, FE-05, page/sticky policies, project feature controls, files, version persistence and cleanup, plus FE-11/12 for collaborative edit, duplication and export. Port page list/detail, feature settings and stickies. Migrate rich and lightweight text surfaces used by work items, comments, intake, Web and Space. Inventory schema nodes, paste/upload, mentions, slash actions, shortcuts, read-only rendering and the editor's disconnected fallback. [Editor](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/editor/src) · [Fallback](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/hooks/use-page-fallback.ts) · [Paste asset tests](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/editor/src/helpers/__tests__/paste-asset.test.ts)

**Check.** Edit and restore a prior version, duplicate a page containing a private uploaded image, reopen all copies after restart and inspect their asset references. Retain legacy marks and unsupported-in-toolbar content across round trips. Edit a sticky, reload, and verify another user sees only permitted content. Test editor IME composition, paste and keyboard-only use with Japanese text.

### FE-11 Live socket, health and offline writes

**W5 · 2 rows, with a W1 feasibility test.** Depends on CORE-01, page access/session revocation, PHP socket supervision and durable document persistence. Preserve Hocuspocus framing, document identification, title messages, awareness, state-vector sync and binary updates. Seed version-2 documents with/without a title and an HTML-only page. Compare materialized `title` and `default` content after restart. Exercise both read-only and writable sessions on an already-loaded document. [Authentication](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/live/src/lib/auth.ts) · [Old document fixtures and two replicas](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/live/tests/integration/hocuspocus-v3.test.ts) · [IndexedDB client](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/editor/src/hooks/use-yjs-setup.ts)

**Check.** Connect old and new clients to two replicas, race edits in different paragraphs and interrupt a writer after acknowledgement. Reconnect, deduplicate updates and verify converged text. Revoke access during a session, test write denial and ensure health responds during reconnection. Keep an old browser profile on its original origin with unsent IndexedDB updates. Use its original URL, certificate, assets and WebSocket address through the upgrade, flush the edits, then open them from the consolidated origin. Keep the original route available for the supported recovery window.

### FE-12 Document conversion, browser export and PDF downloads

**W5 · 2 rows, with a W1 renderer test.** Depends on CORE-01, the page schema and upload fixtures shared with FE-10, page and asset authorization, object duplication worker, document codec, local fonts and the PHP-controlled renderer. The duplication worker replaces asset IDs in HTML. The conversion endpoint consumes `description_html` and `variant` (`rich` or `document`) and returns `description_json` and base64 `description_binary`. Preserve browser Markdown/PDF actions and the independent authenticated PDF POST. [Duplication worker](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/bgtasks/copy_s3_object.py) · [Browser exporter](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/components/pages/modals/export-page-modal.tsx) · [PDF request schema](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/live/src/schema/pdf-export.ts) · [PDF render tests](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/live/tests/lib/pdf/pdf-rendering.test.ts)

**Check.** From a worker with all tabs closed, convert both variants, decode the binary with the existing editor and compare the resulting structure. Reject invalid/empty markup according to the recorded contract. Export fixture pages with Japanese text, mentions, rotated/private images and long tables. Exercise all six paper sizes, both orientations, Unicode filenames and `noAssets`. Inspect attachment headers, page geometry, extracted text and representative rendered pages. Repeat with private and revoked access, an unavailable asset, blocked external egress and Node absent from the serving host.

### FE-13 Analytics and export history

**W6 · 2 rows.** Depends on CORE-01, FE-05/06, reporting/authorization, analytics and issue export jobs, SMTP, artifact storage and expiry. Port supported tabs, filters, charts, drill-downs, export requests, progress and download history. Cover profile-related exports from FE-05 where enabled. [Analytics consumers](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/components/analytics) · [Exporter UI](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/components/exporter) · [Export job](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/bgtasks/export_task.py)

**Check.** Seed issues on known dates with different owners and statuses. Match displayed counts to independently computed fixture totals as filters change. Request an export, close the tab, let the worker deliver and verify the actual downloaded rows/headers against the filter and authorization scope. Reopen history after expiry and exercise worker failure/retry without a duplicate completed export.

### FE-14 Notifications, webhooks and automations

**W6 · 4 rows.** Depends on CORE-01, FE-05/06, notification preferences/digests, unread counts, webhook delivery/logging, project automation and scheduled archive/close. Build inbox detail, bulk actions and link navigation, webhook list/detail/configuration and project automation settings. [Notification store](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/store/notifications/workspace-notifications.store.ts) · [Notification API client](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/services/src/workspace/notification.service.ts) · [Automation scheduler](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/api/plane/bgtasks/issue_automation_task.py)

**Check.** Assign an issue or mention another member and compare inbox state, unread badge and due digest. Use two tabs for bulk updates, follow the issue link and reload. Create a webhook, produce an event, inspect the actual receiver request and retry/error display. Change automation settings as project admin and verify scheduled effects against the configured age. Compare denied direct links for lower privileges.

### FE-15 Space sign-in and recovery

**W7 · 3 rows.** Depends on CORE-01, FE-02, published context, shared member authentication and SMTP. Use the Space namespace for native form actions and callback/recovery destinations. Preserve safe `next_path`, Space policy, selected language and signed-in landing behavior independently of Web navigation. [Space entry](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/space/app/page.tsx) · [Space auth client](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/services/src/auth/sites-auth.service.ts) · [Delivered recovery links](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/admin-svelte/tests/member-recovery.browser.test.ts)

**Check.** Start on a published board requiring identity for an action, complete sign-in and recover the intended destination. Open a Space reset link from the inbox, complete it and sign in again. Test unsafe destinations, stale tokens, a path prefix override and a private project. Verify the same member session across Web/Space and isolation from Admin.

### FE-16 Published boards, old links and metadata

**W7 · 3 rows.** Depends on CORE-01, FE-06/09/10/15, publish policies and all enabled public board, issue, intake, comment, reaction, vote and asset APIs. Laravel renders per-anchor metadata before Svelte runs. Resolve the old workspace/project link by lookup, preserving `board` and `peekId`. Serve the localized Space fallback for unknown routes. [Space root policy](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/space/app/root.tsx) · [Metadata/board loader](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/space/app/issues/%255Banchor%255D/layout.tsx) · [Public issue interactions](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/space/components/issues)

**Check.** With JavaScript disabled, compare two published boards' titles, descriptions, social cards and optional covers. Assert `noindex, nofollow` and generic metadata for unknown/unpublished anchors. With JavaScript enabled, exercise each layout offered for that board, switch public visibility and permission toggles, open the old link, then inspect issue peeks, public intake, comments, reactions and votes as anonymous and as a member. After unpublishing, revisit both URLs and previously returned asset links according to their recorded expiry/policy.

## Release runner and retirement

Run the following existing reference checks from the repository root against a disposable reference stack. Set the fixture credentials, origin, Mailpit URL and Chrome channel expected by each linked test. Supply `TEST_REDIS_URL` for the historical two-replica test. Record assertion and skip counts. The Live reference suite uses doubles for its page API, so replay its fixtures against the real Laravel data store and two PHP collaboration processes for candidate acceptance.

```sh
pnpm --filter @plane/blocks test
pnpm --filter @plane/editor test
pnpm --filter live test
pnpm --filter admin test:routes-browser
pnpm --filter admin test:laravel-session
pnpm --filter admin test:member-recovery-browser
pnpm --filter web test:member-auth-browser
pnpm --filter web test:project-invite-browser
pnpm --filter web test:account-settings-browser
pnpm --filter @plane/i18n sync:check --ci
```

In FE-01, add a root Playwright configuration and ticket-tagged specs, with the candidate origin supplied through `PLANE_TEST_ORIGIN`. New commands below are delivery requirements. Run the app on a provisioned, disposable server. Use another shell for the browser harness, or supply a reachable origin when the harness runs on another host. Stop the server with interrupt after checking restart and shutdown. Production serving must work without access to the harness or any Node process.

```sh
# Root application, clean lockfile installation and existing release fixtures
npm ci
npm run build
php artisan serve --host=127.0.0.1 --port=8000
```

```sh
# Browser harness, with its pinned browser installed
PLANE_TEST_ORIGIN=http://127.0.0.1:8000 npm exec --offline -- playwright test --grep '@FE-11'
PLANE_TEST_ORIGIN=http://127.0.0.1:8000 npm exec --offline -- playwright test
```

Run the complete matrix from the release artifact, including built assets, denied roles, custom prefixes, private/public fixtures, default and stored locales. Keep screenshots for affected layouts, reduced viewport, keyboard focus and empty/error states. Save HTTP and socket traces, the job/delivery receipt, serialized document checks and file hashes with the ticket. Fixtures needed by a release test must fail setup if absent.

Before retiring the old UIs, inspect the npm lockfile and resolved Vite module graph, including lazy editor, PDF, admin and locale chunks. Confirm all browser entries and exports work with old service DNS and external egress disabled. Check Web, Space and Admin app images, Space SSR and Node Live, their ingress defaults, environment files and startup/health scripts have each been replaced or retired. Preserve immutable old assets and the old-origin recovery procedure for previously open tabs through the supported cutover window. Archive the reference test corpus and signed release evidence before removing the legacy pnpm jobs.
