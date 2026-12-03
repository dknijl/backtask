<script lang="ts">
  import { onMount } from "svelte";
  import type { Readable } from "svelte/store";
  import { readInvitation, loginForInvitation, forgetInvitation } from "../../../helpers/invitation-link";

  type Labels = Record<"title" | "accept" | "decline" | "home" | "inactive" | "error" | "loading" | "login", string>;
  let { options }: { options: Readable<{ api: string; labels: Labels }> } = $props();
  let invitation = $state<ReturnType<typeof readInvitation>>(null);
  let endpoint = $state("");
  let name = $state("");
  let state = $state<"loading" | "inactive" | "ready" | "login" | "error">("loading");
  let busy = $state(false);
  let writeError = $state(false);

  onMount(() => {
    const controller = new AbortController();
    async function load() {
      invitation = readInvitation("project");
      if (!invitation) { state = "inactive"; return; }
      endpoint = `${$options.api}/api/workspaces/${encodeURIComponent(invitation.slug)}/projects/${invitation.project}/join/${invitation.id}/`;
      const config: RequestInit = { credentials: "include", cache: "no-store", signal: controller.signal };
      const [details, user] = await Promise.all([fetch(endpoint, config), fetch(`${$options.api}/api/users/me/`, config)]);
      if (details.status === 404) { state = "inactive"; return; }
      if (!details.ok) throw new Error();
      const result = await details.json();
      if (result.responded_at) { state = "inactive"; return; }
      name = result.project?.name ?? "";
      if (user.status === 401 || user.status === 403) state = "login";
      else if (user.ok) state = "ready";
      else throw new Error();
    }
    load().catch(() => { if (!controller.signal.aborted) state = "error"; });
    return () => controller.abort();
  });

  async function respond(accepted: boolean) {
    if (!invitation || busy) return;
    busy = true;
    writeError = false;
    try {
      const result = await fetch(endpoint, { method: "POST", credentials: "include",
        headers: { "Content-Type": "application/json" }, body: JSON.stringify({ accepted, token: invitation.token }) });
      if (result.status === 401) { state = "login"; return; }
      if (!result.ok) throw new Error();
      forgetInvitation("project", invitation.id);
      window.location.assign(accepted ? `/${encodeURIComponent(invitation.slug)}/projects/${invitation.project}/issues/` : "/");
    } catch {
      writeError = true;
    } finally {
      busy = false;
    }
  }
</script>

<main class="flex min-h-screen items-center justify-center bg-canvas px-4 text-primary">
  <section class="w-full max-w-md space-y-5 rounded-lg border border-subtle p-6">
    <h1 class="text-xl font-semibold">{$options.labels.title}</h1>
    {#if name}<p>{name}</p>{/if}
    {#if state === "loading"}<p role="status">{$options.labels.loading}</p>
    {:else if state === "login" && invitation}
      <button class="rounded bg-accent-primary px-4 py-2 text-on-color" onclick={() => invitation && loginForInvitation("project", invitation)}>{$options.labels.login}</button>
    {:else if state === "ready"}
      <div class="flex gap-3">
        <button class="rounded bg-accent-primary px-4 py-2 text-on-color" disabled={busy} onclick={() => respond(true)}>{$options.labels.accept}</button>
        <button class="rounded border border-subtle px-4 py-2" disabled={busy} onclick={() => respond(false)}>{$options.labels.decline}</button>
      </div>
      {#if writeError}<p role="alert">{$options.labels.error}</p>{/if}
    {:else}
      <p role="status">{state === "inactive" ? $options.labels.inactive : $options.labels.error}</p>
      <a href="/" class="underline">{$options.labels.home}</a>
    {/if}
  </section>
</main>
