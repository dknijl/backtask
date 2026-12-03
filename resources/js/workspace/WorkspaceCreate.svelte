<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";

  import lockup from "../auth/brand/plane-lockup.svg?url";
  let { adminBase, email }: { adminBase?: string; email?:string } = $props();
  const config = $derived(adminBase ? null : apiRequest("web","/api/instances/"));
  let name = $state("");
  let slug = $state("");
  let customSlug = $state(false);
  let size = $state("");
  let pending = $state(false);
  let error = $state("");
  const sizes = ["Just myself", "2-10", "11-50", "51-200", "201-500", "500+"];

  async function create(event: SubmitEvent) {
    event.preventDefault();
    if (pending) return;
    pending = true;
    error = "";
    try {
      if (adminBase) {
        const available = await apiRequest(
          "admin",
          "/api/instances/workspace-slug-check/?" + new URLSearchParams({ slug })
        );
        if (available.status !== true) {
          error = t("workspace_creation.errors.validation.url_already_taken");
          pending = false;
          return;
        }
      }
      const workspace = await apiRequest(
        adminBase ? "admin" : "web",
        adminBase ? "/api/instances/workspaces/" : "/api/workspaces/",
        "POST",
        {
          name,
          slug,
          organization_size: size,
        }
      );
      if (typeof workspace?.slug !== "string") throw new Error("Missing created workspace");
      if (!adminBase) await apiRequest("web","/api/users/me/profile/","PATCH",{last_workspace_id:workspace.id});
      location.assign(adminBase ? adminBase + "/workspace/" : "/" + encodeURIComponent(workspace.slug) + "/");
    } catch {
      error = t("workspace_creation.toast.error.message");
      pending = false;
    }
  }
</script>
<svelte:head><title>{t("create_workspace")} · Plane</title></svelte:head>
{#snippet fields()}
<h1 class:text-h5-semibold={adminBase}>{t(adminBase ? "create_workspace" : "workspace_creation.heading")}</h1>
<form class:admin-fields={adminBase} onsubmit={create} aria-busy={pending}>
  <fieldset class:grid={adminBase} class:gap-4={adminBase} disabled={pending}>
  <label>{t("workspace_creation.form.name.label")}
    <input name="name" bind:value={name} maxlength="80" required oninput={(e) => {
      if (!customSlug) slug = e.currentTarget.value.toLowerCase().trim().replace(/\s+/g, "-").replace(/[^a-z0-9_-]/g, "").slice(0,48);
    }} />
  </label>
  <label>{t("workspace_creation.form.url.label")}
    <input name="slug" bind:value={slug} pattern="[a-z0-9_\-]+" maxlength="48" required oninput={() => customSlug = true} />
  </label>
  <label>{t("workspace_creation.form.organization_size.label")}
    <select name="organization_size" bind:value={size} required>
      <option value="">{t("workspace_creation.form.organization_size.placeholder")}</option>
      {#each sizes as option (option)}<option value={option}>{option === "Just myself" ? "1" : option}</option>{/each}
    </select>
  </label>
  {#if error}<p role="alert">{error}</p>{/if}
  <button type="submit" class:primary-action={adminBase} disabled={pending}>{t(pending ? "workspace_creation.button.loading" : "create_workspace")}</button>
  </fieldset>
</form>

{/snippet}
{#if adminBase}{@render fields()}{:else}
  <main class="create-team"><header><a data-plane-nav href="/"><img src={lockup} width="96" alt="Plane"/></a><span>{email}</span></header>
    <section>{#await config}<p role="status">{t("loading")}</p>{:then instance}{#if instance?.config?.is_workspace_creation_disabled}
      <h1>{t("workspace_creation.errors.creation_disabled.title")}</h1><p>{t("workspace_creation.errors.creation_disabled.description")}</p>
      <a href={"mailto:?subject="+encodeURIComponent(t("workspace_creation.request_email.subject"))}>{t("workspace_creation.errors.creation_disabled.request_button")}</a>
    {:else}{@render fields()}{/if}{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}</section>
  </main>
{/if}
<style>
  .create-team{display:grid;grid-template-columns:20% 1fr;height:100dvh;max-width:none;margin:0;padding:0;position:relative;align-items:center}
  .create-team header:before{content:"";position:absolute;left:7%;height:100%;top:0;border-left:1px solid var(--border-subtle,#e5e5e5)}
  .create-team header a{position:absolute;left:7%;top:40px;background:var(--bg-surface-1,white);padding:12px 3px;transform:translateX(-28%)}
  .create-team header span{position:absolute;right:5%;top:46px;font-size:13px}
  .create-team section{width:min(24rem,90%)}.create-team h1{margin:0 0 36px}.create-team form{width:100%}.create-team fieldset{border:0;padding:0;margin:0;display:grid;gap:18px;min-width:0}.create-team fieldset{margin:0;padding:0;border:0;display:grid;gap:16px;min-width:0}
  @media(max-width:639px){.create-team{display:block;padding:110px 24px 24px}.create-team header:before{display:none}.create-team section{width:100%}.create-team header a{left:24px;top:25px;transform:none}.create-team header span{top:40px}}
</style>
