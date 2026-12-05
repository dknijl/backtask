<script lang="ts">
  import type { Account, Guard } from "./client";
  import { t } from "../surface";
  import AccountDetails from "./AccountDetails.svelte";
  import Preferences from "./Preferences.svelte";
  import NotificationSettings from "./NotificationSettings.svelte";
  import AccountPassword from "./AccountPassword.svelte";
  import "../../css/profile.css";
  import SessionForm from "./SessionForm.svelte";

  let { user, guard }: { user: Account; guard: Guard } = $props();
  const title = $derived(t(guard === "admin" ? "auth.instance_admin.title" : "common.your_profile"));
  const action = $derived(
    guard === "admin"
      ? "/api/instances/admins/sign-out/"
      : guard === "space"
        ? "/auth/spaces/sign-out/"
        : "/auth/sign-out/"
  );
</script>
<svelte:head><title>{title} · Backtask</title></svelte:head>
<div class="account-settings">
{#if guard==="web"}
  {#if location.pathname.includes("/preferences")}<Preferences {user}/>
  {:else if location.pathname.includes("/notifications")}<NotificationSettings/>
  {:else if location.pathname.includes("/security")}<AccountPassword currentRequired={!user.is_password_autoset}/>
  {:else}<AccountDetails {user}/>{/if}
{:else}<h1>{title}</h1><p>{user.display_name}</p><p>{user.email}</p>{/if}
{#if guard!=="web"}<SessionForm {guard} {action} label={t("sign_out")} />{/if}
</div>
