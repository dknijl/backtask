<script lang="ts">
  import type { Boot } from "../surface";
  import MemberSignIn from "../auth/MemberSignIn.svelte";
  import Recovery from "../auth/Recovery.svelte";
  import PublishedBoard from "./PublishedBoard.svelte";
  import NotFound from "./NotFound.svelte";
  import PoweredBy from "./PoweredBy.svelte";
  import SpaceUser from "./SpaceUser.svelte";
  import loggedIn from "./user-logged-in.svg?url";
  import lockup from "../auth/brand/plane-lockup.svg?url";
  import "../../css/space.css";
  let { boot }: { boot: Boot } = $props();
  const spacePath = $derived(boot.spacePath ?? "/spaces");
</script>
{#if boot.screen === "published-board" && boot.project && boot.anchor && boot.items}
  <PublishedBoard anchor={boot.anchor} project={boot.project} items={boot.items} settings={boot.settings ?? {}} {spacePath} />
{:else if boot.screen === "not-found"}
  <div class="plane-original space-surface"><NotFound/></div>
{:else if boot.screen === "forgot-password" || boot.screen === "reset-password"}
  <Recovery guard="space" reset={boot.screen === "reset-password"} home={spacePath.replace(/\/$/, "") + "/"} />
{:else if boot.user}
  <div class="plane-original space-surface"><header class="space-welcome-header"><img src={lockup} alt="Plane" width="114" height="24"/><SpaceUser user={boot.user} {spacePath}/></header>
    <main class="space-welcome"><div><div class="space-art"><img src={loggedIn} alt="User already logged in"/></div><h1>Nice! Just one more step.</h1><p>Enter the public-share URL or link of the view or Page you are trying to see in the browser's address bar.</p></div></main><PoweredBy/></div>
{:else}<MemberSignIn guard="space" />{/if}
