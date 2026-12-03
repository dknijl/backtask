<script lang="ts">
  import { onMount, untrack } from "svelte";
  import { apiRequest, type Account } from "./client";
  import { t } from "../surface";
  import lockup from "./brand/plane-lockup.svg?url";
  import ProfileImage from "./ProfileImage.svelte";
  import SessionForm from "./SessionForm.svelte";
  import "../../css/profile.css";
  import "../../css/onboarding.css";
  type Workspace = { id: string; name: string; slug: string };
  type Invite = { id: string; workspace: Workspace };
  type Progress = {
    profile_complete?: boolean;
    workspace_create?: boolean;
    workspace_join?: boolean;
    workspace_invite?: boolean;
  };
  let { user }: { user: Account } = $props();
  let account = $state(untrack(() => user)),
    firstName = $state(untrack(() => user.first_name ?? "")),
    password = $state(""),
    confirm = $state("");
  let step = $state<"loading" | "profile" | "workspace" | "invite">("loading"),
    progress = $state<Progress>({});
  let workspaces = $state<Workspace[]>([]),
    invites = $state<Invite[]>([]),
    joined = $state<string[]>([]),
    creating = $state(false);
  let name = $state(""),
    slug = $state(""),
    size = $state(""),
    customSlug = $state(false),
    restricted = $state(false),
    admin = $state(false);
  let invitesForm = $state([
      { email: "", role: "15" },
      { email: "", role: "15" },
      { email: "", role: "15" },
    ]),
    busy = $state(false),
    error = $state("");
  const path = "/api/users/me/",
    invitationsPath = path + "workspaces/invitations/";
  const sizes = ["Just myself", "2-10", "11-50", "51-200", "201-500", "500+"];
  const teams = $derived(invitesForm.filter((row) => row.email.trim()));
  let workspace = $state<Workspace>();
  let switchDialog = $state<HTMLDialogElement>();
  const stepNumber = $derived(step === "profile" ? 1 : step === "workspace" ? 2 : 3);
  const stepCount = $derived(invites.length && step !== "invite" ? 2 : 3);
  onMount(load);
  async function load() {
    try {
      const [profile, rows, incoming, instance, adminFlag] = await Promise.all([
        apiRequest("web", path + "profile/"),
        apiRequest("web", path + "workspaces/"),
        apiRequest("web", invitationsPath),
        apiRequest("web", "/api/instances/"),
        apiRequest("web", path + "instance-admin/"),
      ]);
      workspaces = rows;
      invites = incoming;
      progress = profile.onboarding_step ?? {};
      workspace = workspaces.find((w) => w.id === profile.last_workspace_id) ?? workspaces[0];
      restricted = !!instance.config.is_workspace_creation_disabled;
      admin = adminFlag.is_instance_admin;
      if (profile.is_onboarded) {
        location.replace(workspace ? "/" + encodeURIComponent(workspace.slug) + "/" : "/");
        return;
      }
      step = progress.profile_complete
        ? progress.workspace_create && workspace
          ? "invite"
          : "workspace"
        : "profile";
    } catch {
      error = t("instance_settings.load_error");
    }
  }
  async function update(fields: Progress, extra = {}) {
    const next = { ...progress, ...fields };
    await apiRequest("web", path + "profile/", "PATCH", { onboarding_step: next, ...extra });
    progress = next;
  }
  async function finish() {
    await apiRequest("web", path + "onboard/", "PATCH", { is_onboarded: true });
    location.assign(workspace ? "/" + encodeURIComponent(workspace.slug) + "/" : "/");
  }
  async function act(action: () => Promise<void>) {
    if (busy) return;
    busy = true;
    error = "";
    try {
      await action();
    } catch (e) {
      error =
        e instanceof Error && e.name === "ApiValidationError"
          ? e.message
          : t("something_went_wrong_please_try_again");
    } finally {
      busy = false;
    }
  }
  async function profileStep() {
    if (account.is_password_autoset && password) {
      if (password !== confirm) return;
      account = await apiRequest("web", "/auth/set-password/", "POST", { password });
    }
    await apiRequest("web", path, "PATCH", { first_name: firstName.trim() });
    await update({ profile_complete: true });
    if (workspaces.length) await finish();
    else step = "workspace";
  }
  async function workspaceStep() {
    if (!creating && joined.length) {
      await apiRequest("web", invitationsPath, "POST", { invitations: joined });
      workspace = invites.find((item) => joined.includes(item.id))?.workspace;
      await update({ workspace_join: true }, { last_workspace_id: workspace?.id });
      await finish();
      return;
    }
    if (!workspace)
      workspace = await apiRequest("web", "/api/workspaces/", "POST", { name, slug, organization_size: size });
    await update({ workspace_create: true }, { last_workspace_id: workspace?.id });
    if (size === "Just myself") await finish();
    else step = "invite";
  }
  async function inviteStep(skip: boolean) {
    if (!skip && teams.length && workspace)
      await apiRequest("web", "/api/workspaces/" + encodeURIComponent(workspace.slug) + "/invitations/", "POST", {
        emails: teams.map((row) => ({ email: row.email, role: Number(row.role) })),
      });
    await update({ workspace_invite: true });
    await finish();
  }
</script>
<main class="plane-original onboarding">
{#if step!=="loading"}
<div class="onboard-progress" role="progressbar" aria-label={t("common.progress")} aria-valuemin={0} aria-valuemax={stepCount} aria-valuenow={stepNumber}>
  <div style:width={stepNumber/stepCount*100+"%"}></div>
</div>
{/if}
<header>
  <div class="onboard-brand">{#if step==="workspace"}<button aria-label={t("common.go_back")} type="button" onclick={()=>step="profile"}>‹</button>{/if}<a href="/"><img src={lockup} width="95" height="20" alt="Plane"/></a></div>
  <details><summary>{account.first_name||account.display_name||account.email}</summary><button type="button" onclick={e=>{e.currentTarget.closest("details")?.removeAttribute("open");switchDialog?.showModal()}}>Wrong e-mail address?</button></details>
</header>
<dialog class="profile-dialog" bind:this={switchDialog}><h2>Switch account</h2><p>If you have signed up via <b>{account.email}</b> un-intentionally, you can switch your account to a different one from here.</p>
  <div class="profile-actions"><button type="button" onclick={()=>switchDialog?.close()}>{t("cancel")}</button><SessionForm guard="web" action="/auth/sign-out/" label="Switch account"/></div>
</dialog>
<div class="onboarding-step"><div>
{#if step==="loading"}{#if !error}<p role="status">{t("loading")}</p>{:else}<button onclick={load}>{t("common.retry")}</button>{/if}
{:else if step==="profile"}<form onsubmit={e=>{e.preventDefault();void act(profileStep)}}>
  <div><h1>Create your profile.</h1><p>This is how you will appear in Plane.</p></div>
  <ProfileImage user={account} avatarOnly/>
  <label>Name<input name="first_name" placeholder="Enter your full name" maxlength="50" autocomplete="name" required bind:value={firstName}/></label>
  {#if account.is_password_autoset}<details><summary>{t("auth.common.password.set_password")}</summary><label>{t("password")}<input type="password" name="password" minlength="8" autocomplete="new-password" bind:value={password}/></label><label>{t("auth.common.password.confirm_password.label")}<input type="password" autocomplete="new-password" bind:value={confirm}/></label></details>{/if}
  <button class="primary" disabled={busy||!firstName.trim()||!!account.is_password_autoset&&confirm!==password}>Continue</button>
</form>
{:else if step==="workspace"}
  {#if invites.length && !creating}<form onsubmit={e=>{e.preventDefault();void act(workspaceStep)}}>
    <div><h1>Join invites or create a workspace</h1><p>All your work — unified.</p></div>
    {#each invites as invite (invite.id)}<label class="workspace-option"><input type="checkbox" value={invite.id} bind:group={joined}/>{invite.workspace.name}</label>{/each}
    <button class="primary" disabled={busy||!joined.length}>Continue</button>{#if !restricted||admin}<button type="button" onclick={()=>creating=true}>Create workspace</button>{/if}
  </form>
  {:else if restricted&&!admin}<h1>{t("create_workspace")}</h1><p>You don't seem to have any invites to a workspace and your instance admin has restricted creation of new workspaces. Please ask a workspace owner or admin to invite you to a workspace first and come back to this page.</p>
  {:else}<form onsubmit={e=>{e.preventDefault();void act(workspaceStep)}}>
    <div><h1>Create your workspace</h1><p>All your work — unified.</p></div>
    <label>{t("workspace_creation.form.name.label")}<input name="name" required maxlength="80" bind:value={name} oninput={e=>{if(!customSlug)slug=e.currentTarget.value.toLowerCase().replace(/[^a-z0-9_-]+/g,"-").replace(/^-+|-+$/g,"").slice(0,48)}}/></label>
    <label>{t("workspace_creation.form.url.label")}<input name="slug" required maxlength="48" pattern="[a-z0-9_\-]+" bind:value={slug} oninput={()=>customSlug=true}/></label>
    <label>{t("workspace_creation.form.organization_size.label")}<select name="organization_size" required bind:value={size}><option value="">{t("workspace_creation.form.organization_size.placeholder")}</option>{#each sizes as n}<option value={n}>{n}</option>{/each}</select></label>
    <button class="primary" disabled={busy}>Continue</button>{#if invites.length}<button type="button" onclick={()=>creating=false}>{t("common.go_back")}</button>{/if}
  </form>{/if}
{:else}<form onsubmit={e=>{e.preventDefault();void act(()=>inviteStep(false))}}>
  <div><h1>Invite your teammates</h1><p>Work in plane happens best with your team. Invite them now to use Plane to its potential.</p></div>
  {#each invitesForm as invite,index}<div class="invite-row"><input type="email" aria-label={t("email")} placeholder="name@company.com" bind:value={invite.email}/><select bind:value={invite.role} aria-label={t("role")}><option value="5">{t("role_details.guest.title")}</option><option value="15">{t("member")}</option><option value="20">{t("role_details.admin.title")}</option></select><button type="button" aria-label={t("remove")} disabled={invitesForm.length===1} onclick={()=>invitesForm.splice(index,1)}>×</button></div>{/each}
  <button type="button" onclick={()=>invitesForm.push({email:"",role:"15"})}>Add another</button><button class="primary" disabled={busy||!teams.length}>Continue</button><button type="button" disabled={busy} onclick={()=>act(()=>inviteStep(true))}>I’ll do it later</button>
</form>{/if}
{#if error}<p role="alert">{error}</p>{/if}
</div></div>
</main>
