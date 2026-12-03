<script lang="ts">
  import type { Account } from "../auth/client";
  import SessionForm from "../auth/SessionForm.svelte";
  let { user, spacePath }: { user: Account | null; spacePath: string } = $props();
  const signIn = $derived(
    spacePath.replace(/\/$/, "") + "/?" + new URLSearchParams({ next_path: location.pathname + location.search })
  );
  const label = $derived(user?.display_name || user?.email || "");
</script>
{#if user}
  <details class="space-account"><summary aria-label={user.email}>{#if user.avatar_url}<img src={user.avatar_url} alt=""/>{:else}<span>{label[0]?.toUpperCase()}</span>{/if}{label}</summary>
    <div><p>{user.email}</p><SessionForm guard="space" action="/auth/spaces/sign-out/" label="Sign out"><input type="hidden" name="next_path" value={location.pathname + location.search}/></SessionForm></div>
  </details>
{:else}<a class="space-login" href={signIn}>Sign in</a>{/if}
