# Migrating Plane from React to Svelte

Historical rewrite record. Source paths and comparison commands refer to the [archived checkout](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/docs/svelte-migration.md). Current installation and verification instructions are in the [local guide](rewrite-inventory/local.md).


The [full-project rewrite plan](full-rewrite.md) defines how Laravel will serve all three Svelte surfaces, published metadata and collaboration from the root project. The SvelteKit pilots and deployment targets below describe the earlier migration stage.

Admin now uses SvelteKit throughout `/god-mode/`, including first-run setup, sign-in, sign-out, workspaces, authentication providers, email, AI, image and General settings. Web and Space mount shared Svelte forms for signup, sign-in and password recovery within their existing React Router applications. Fresh source Compose installations use Laravel for authentication and sessions. Django asks Laravel to validate the session before applying permissions to settings requests. The previous React Admin workspace is available as `admin-react` for comparison.

Target Svelte 5, SvelteKit and TypeScript. The browser migration is complete when all three frontends ship without React, including their lazy-loaded features. The final milestone removes the remaining React dependencies from the workspace, including server-side PDF rendering and development tools. The [Laravel migration plan](laravel-migration.md) describes when authentication and application data move from Django to Laravel.

## Deployment targets

| Surface              | Proposed SvelteKit target                                                   | Behavior to preserve                                                                                                                 |
| -------------------- | --------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------ |
| Admin · `/god-mode/` | Static SPA using `adapter-static`, root `ssr = false`, and a Caddy fallback | First-run setup, admin sign-in, protected settings and direct links under the configured base path                                   |
| Space · `/spaces/`   | Node server using `adapter-node`                                            | Published links return per-project social metadata in the initial HTML. Browser interactions respect the project's publish settings. |
| Web · `/`            | Static SPA using the same build pattern as Admin                            | Workspace and project permissions, trailing slashes, bookmarked URLs, legacy redirects, and back/forward navigation                  |

These targets match the three apps' current rendering modes. Keep the existing local ports and public `VITE_*` settings. Map each app's base path into SvelteKit and route its generated assets to the correct build. Space also needs an API address reachable from its server process. [Plane proxy](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/proxy/Caddyfile.ce) · [SvelteKit SPA hosting](https://svelte.dev/docs/kit/single-page-apps) · [SvelteKit Node hosting](https://svelte.dev/docs/kit/adapter-node)

## Admin verification

The `admin` workspace builds the static SvelteKit site in `apps/admin-svelte/build`. The standalone Admin image packages this directory at the path consumed by the all-in-one image. During local development `pnpm dev` starts Svelte Admin on port 3001 using the public environment settings in `apps/admin/.env`.

Compose migrates the Laravel session tables before starting its HTTP service. Existing users sign back in with their current password. To switch an existing installation, follow the driver and session cutover steps in the [self-hosting guide](laravel-self-hosting.md#switch-or-roll-back-an-authority).

### Run the General settings browser contract

Use a disposable instance with password sign-in enabled, one instance admin and a separate workspace member who has no instance-admin role. Serve Svelte Admin, the public Laravel login endpoints and the Django settings API through the same origin. The [browser contract](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/admin-svelte/tests/general.browser.test.ts) covers sign-in and General settings through the deployed URL. Fresh sessions use Japanese. Set `PLANE_TEST_LANGUAGE=en` to exercise the same scenario with English saved as the user preference.

After `pnpm install --frozen-lockfile`, install the matching headless Chromium with `pnpm --filter admin exec playwright-core install chromium --only-shell`, or set `PLANE_TEST_BROWSER_CHANNEL=chrome` to use an installed Chrome. Export the two accounts' credentials as `PLANE_TEST_ADMIN_EMAIL`, `PLANE_TEST_ADMIN_PASSWORD`, `PLANE_TEST_MEMBER_EMAIL` and `PLANE_TEST_MEMBER_PASSWORD`. Set the URL to the Admin base path on the disposable deployment.

```sh
PLANE_TEST_ADMIN_URL=http://localhost/god-mode/ pnpm --filter admin test:general-browser
```

Run `pnpm --filter admin test:routes-browser` with the same environment to check Japanese sign-in, sign-out and every Svelte Admin deep link from a browser whose preferred language is English.

With both authentication drivers set to Laravel, `pnpm --filter admin test:laravel-session` checks sign-in and server-side session revocation for Admin, Web and Space. It also checks that signing out of Admin preserves the workspace session in the same browser.

The General test returns a temporary HTTP 503 for the first save in the browser. The retry goes to Django. After checking the saved instance name on reload, the test restores the original name. The on-premises build does not collect or send instance usage statistics.

### Preview the SvelteKit pilot

The [preview Caddyfile](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/admin-svelte/Caddyfile.preview) serves the SvelteKit site throughout the Admin prefix and proxies other requests upstream. Run these commands from the repository root.

```sh
pnpm install --frozen-lockfile
VITE_API_BASE_URL='' VITE_ADMIN_BASE_PATH=/god-mode pnpm turbo run build --filter=admin
PLANE_UPSTREAM=127.0.0.1:8000 caddy run --config apps/admin-svelte/Caddyfile.preview --adapter caddyfile
```

Caddy listens at `http://127.0.0.1:3003`. Point `PLANE_UPSTREAM` at the disposable Plane backend or its existing proxy. Set `ADMIN_BASE_URL` on both backends and include the preview origin in Django’s CSRF trusted origins so sign-in and first-run setup return to the preview. Set `PILOT_PORT` to change the listener. For a custom Admin prefix, set the same `VITE_ADMIN_BASE_PATH` when building and starting Caddy, and set Django's `ADMIN_BASE_PATH` to match.

Run the browser contract above with `PLANE_TEST_ADMIN_URL=http://127.0.0.1:3003/god-mode/`. A direct visit or refresh should load `_admin-svelte` assets. Sign-in and every settings page load assets from the same SvelteKit build.

## Shared code to port as each route needs it

**Data and state.** Reuse typed API clients, credential handling and domain operations. Separate React imports from the MobX root stores. A Svelte subscriber to an existing observable should receive its current value immediately and dispose its MobX reaction on unsubscribe. Keep mutations in the owning store. Use Svelte's `$state` and `$derived` for local form values and dirty state. When replacing SWR, test cache invalidation, errors and stale responses after navigation. Scope Space's user and language data to the request or component tree. [API service](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/services/src/api.service.ts) · [SvelteKit state management](https://svelte.dev/docs/kit/state-management)

**Components and styling.** Reuse Propel's CSS tokens and Plane's themes. Implement the first button, input and switch with native controls and Svelte, then port the `@plane/blocks` composites as routes consume them. Carry over the keyboard, focus-return and dismissal tests for dialogs and menus. Document where Svelte primitives live in the repo's component convention when the pilot lands. [Shared CSS](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/tailwind-config/index.css) · [Existing component tests](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/blocks/src/dialog/confirm-dialog.test.tsx)

**Types, hooks and language.** Split domain exports from React presentation types and icon components. Move reusable behavior out of `@plane/hooks` as callers migrate. Share i18next resources, ICU and namespace loading through a framework-neutral entry point. Preserve this checkout's Japanese default, English fallback, and stored language preference. [Filter types](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/types/src/rich-filters/config/filter-config.ts) · [i18n initialization](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/i18n/src/core/instance.ts) · [Language defaults](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/i18n/src/constants/language.ts)

## Rollout order and acceptance tests

1. **Verify the Admin release.** Exercise setup, sign-in and sign-out, workspace management, authentication providers, email and remaining settings on the standalone and all-in-one images before deploying. [Admin routes](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/admin/app/routes.ts)
2. **Prove editor compatibility while Admin is being finished.** Separate the Tiptap schema and document conversions from React hooks and node views. Build a Svelte editor host with explicit mount and teardown. Open an existing document in React and Svelte simultaneously. Edit its title and body from both clients, disconnect one client, reconnect, then reopen in React. Require both edits to survive. Keep the Yjs `title` and `default` fragments, IndexedDB document key, and Hocuspocus protocol compatible. Test read-only mode, mentions, images, tables and undo. [Editor setup](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/editor/src/hooks/use-collaborative-editor.ts) · [Offline persistence](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/packages/editor/src/hooks/use-yjs-setup.ts) · [Live integration tests](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/live/tests/integration/hocuspocus-v3.test.ts)
3. **Move Space.** Start with the published board and its server-side metadata, then port enabled views, issue details and public interactions, including comments that use the editor. Check the initial HTML with JavaScript disabled. Test two different anchors concurrently, missing projects, signed-out access, and a legacy project link carrying `board` and `peekId`. Cut over the whole prefix after these pass. [Space routes](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/space/app/routes.ts) · [Published board metadata](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/space/app/issues/%255Banchor%255D/layout.tsx)
4. **Move Web in route families.** Start with the authenticated shell, workspace/project directory and settings. Follow with the issue list and detail, then cycles, modules, intake and views. Port the remaining account, invitation, onboarding, analytics and page flows against the route manifest. Schedule drag-and-drop boards, virtualized lists, collaborative pages and export with their respective dependencies. Preserve the core/extended route merge and legacy redirects. For issues, exercise the current checkout's project panel setting, Japanese search text, filters, cursor pagination, opening/closing a detail and browser Back. Verify old issue UUID links still resolve to their human-readable URLs. [Web routes](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/app/routes/core.ts) · [Route merging](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/app/routes/helper.ts) · [Issue list URL tests](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/helpers/project-issue-list-location.test.mjs)

## Cutover, rollback and completion

Give each URL one owner at a time. On partially migrated surfaces, use an explicit route map at the proxy and full-document navigation in both directions across the boundary. Keep old hashed assets available for open tabs. Keep the API, authentication, live, static-file and upload routes ahead of the web fallback. Exercise both standalone containers and the all-in-one image, which serves Admin and Web directly and starts Space with a separate Supervisor command. [All-in-one proxy](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/proxy/Caddyfile.aio.ce) · [Image assembly](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/deployments/aio/community/Dockerfile) · [Supervisor configuration](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/deployments/aio/community/supervisor.conf) · [SvelteKit link handling](https://svelte.dev/docs/kit/link-options)

Before each switch, run the unit tests for each implementation and the same browser scenarios against both builds. Record browser errors, failed saves, initial JS transfer and time until a representative route accepts input. If a protected route exposes data, a saved change disappears, or an existing document cannot round-trip, restore the previous route map or image and rerun the same scenario with the same data. Rehearse this rollback in staging before sending production traffic.

Finish browser migration by checking production bundle module graphs, including lazy editor and export chunks, for React and React DOM. Web has its own PDF/Markdown export flow. Compare page sizes, image inclusion and representative exported files before moving that flow to a compatible renderer. Live also renders PDFs through React. Replace that renderer and run its PDF tests before removing its React dependency. Retire the old shells, React Router and Next compatibility shims, React Storybook integration, React Doctor, React-specific peers and overrides. Trace remaining transitive packages, including Propel's CSS distribution, with `pnpm why -r react` and `pnpm why -r react-dom`. Confirm the clean install, build, checks and feature tests pass from the final lockfile. [Web export flow](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/components/pages/modals/export-page-modal.tsx) · [Live PDF renderer](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/live/src/lib/pdf/plane-pdf-exporter.tsx) · [PDF tests](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/live/tests/lib/pdf/pdf-rendering.test.ts)
