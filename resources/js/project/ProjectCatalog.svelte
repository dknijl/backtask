<script lang="ts">
  import { apiRequest, ApiValidationError } from "../auth/client";
  import { t } from "../surface";
  import StateReplacement from "./StateReplacement.svelte";
  import CatalogFields from "./CatalogFields.svelte";
  import { labelsToRemove, stateGroups, type CatalogEntry, type CatalogKind } from "./catalog";
  let {
    slug,
    project,
    identifier,
    kind,
    mayWrite,
    backtask=false,
  }: { slug: string; project: string; identifier: string; kind: CatalogKind; mayWrite: boolean; backtask?:boolean } = $props();
  const root = $derived("/" + encodeURIComponent(slug));
  let query = $state(""), createGroup = $state("backlog");
  const path = $derived(
    "/api/workspaces" +
      root +
      "/projects/" +
      encodeURIComponent(project) +
      "/" +
      (kind === "states" ? "states" : "issue-labels") +
      "/"
  );
  let revision = $state(0),
    editing = $state(""),
    confirming = $state(""),
    pending = $state(false),
    error = $state("");
  const entries = $derived.by((): Promise<CatalogEntry[]> => {
    void revision;
    return apiRequest("web", path);
  });
  function refresh() {
    editing = "";
    confirming = "";
    error = "";
    revision++;
  }
  async function move(row:CatalogEntry,direction:"up"|"down") {
    if(pending) return;
    pending=true;error="";
    try {
      await apiRequest("web",path+row.id+"/position/","POST",{direction});
      refresh();
    } catch(failure) {error=failure instanceof ApiValidationError?failure.message:t("something_went_wrong_please_try_again");}
    finally {pending=false;}
  }
  async function change(row: CatalogEntry, makeDefault: boolean) {
    if (pending) return;
    pending = true;
    error = "";
    try {
      const endpoint = path + encodeURIComponent(row.id) + "/";
      if (makeDefault) await apiRequest("web", endpoint + "mark-default/", "POST", {});
      else await apiRequest("web", endpoint, "DELETE");
      refresh();
    } catch (failure) {
      error = failure instanceof ApiValidationError ? failure.message : t("something_went_wrong_please_try_again");
      confirming = "";
      revision++;
    } finally {
      pending = false;
    }
  }
</script>
<svelte:head><title>{t("project_settings."+kind+".heading")} · {identifier} · Backtask</title></svelte:head>
<section class="settings-panel catalog-settings"><h1>{t("project_settings."+kind+".heading")}</h1><p>{t("project_settings."+kind+".description")}</p>
{#if error}<p role="alert">{error}</p>{/if}
{#await entries}<p role="status">{t("loading")}</p>
{:then rows}
  {#if kind==="labels"}<div class="catalog-toolbar"><input type="search" aria-label={t("search")} placeholder={t("search")} bind:value={query}/>{#if mayWrite && rows.length}<button data-create-entry onclick={()=>editing="new"}>{t("common.create")}</button>{/if}</div>{/if}
  {#if editing==="new"}<CatalogFields {path} {kind} {rows} initialGroup={createGroup} saved={refresh} cancel={()=>editing=""}/>{/if}
  {#if kind==="labels" && !rows.length && editing!=="new"}<div class="catalog-empty"><h2>{t("project_settings.empty_state.labels.title")}</h2><p>{t("project_settings.empty_state.labels.description")}</p>{#if mayWrite}<button data-create-entry onclick={()=>editing="new"}>{t("settings_empty_state.labels.cta_primary")}</button>{/if}</div>{/if}
  {#each (kind==="states"?[...stateGroups,...(rows.some(r=>r.group==="triage")?["triage"]:[])]:[""]) as group}
    {#if kind==="states"}<div class="catalog-group"><strong>{t("workspace_projects.state."+group)}</strong>
      {#if mayWrite && group!=="triage"}<button class="secondary" aria-label={t("common.create")+" · "+t("workspace_projects.state."+group)} data-create-entry onclick={()=>{createGroup=group;editing="new"}}>+</button>{/if}</div>{/if}
    <ul class="catalog">{#each rows.filter(r=>(!group||r.group===group)&&r.name.toLocaleLowerCase().includes(query.toLocaleLowerCase())) as row (row.id)}
    <li data-entry={row.id}>
      {#if editing === row.id}
        <CatalogFields {path} {kind} {row} {rows} saved={refresh} cancel={()=>editing=""} />
      {:else}
        <strong><span class="swatch" style:background-color={row.color}></span>{row.name}</strong>
        {#if kind === "labels" && row.parent}<span>{t("common.parent")} · {rows.find(candidate=>candidate.id===row.parent)?.name ?? "—"}</span>{/if}
        {#if row.description}<p class="description">{row.description}</p>{/if}
        {#if mayWrite && row.group !== "triage"}
          <div class="actions">
            {#if kind === "states"}
              <label class="inline-control"><input type="radio" name="default_state" checked={row.default} disabled={pending || row.default} onchange={()=>change(row,true)} />{t("common.default")}</label>
            {/if}
            <button type="button" class="secondary" disabled={pending} onclick={()=>{editing=row.id;confirming="";error="";}}>{t("edit")}</button>
            {#if kind === "states" && backtask}
              {@const siblings=rows.filter(entry=>entry.group===row.group)}
              {#if siblings.length>1}
                <button type="button" class="secondary" aria-label={row.name+"を上へ"} disabled={pending || siblings[0].id===row.id} onclick={()=>move(row,"up")}>↑</button>
                <button type="button" class="secondary" aria-label={row.name+"を下へ"} disabled={pending || siblings[siblings.length-1].id===row.id} onclick={()=>move(row,"down")}>↓</button>
              {/if}
            {/if}
            {#if confirming === row.id && kind === "states" && backtask}
              <StateReplacement {path} {row} saved={refresh} cancel={()=>confirming=""} />
            {:else if confirming === row.id}
              {#if kind === "labels"}
                <span>{t("delete")} · {labelsToRemove(rows,row.id).map(label=>label.name).join(", ")}</span>
              {/if}
              <button type="button" disabled={pending} onclick={()=>change(row,false)}>{t("confirm")}</button>
              <button type="button" class="secondary" disabled={pending} onclick={()=>confirming=""}>{t("cancel")}</button>
            {:else if !row.default || (backtask && kind==="states")}
              <button type="button" class="secondary" disabled={pending} onclick={()=>confirming=row.id}>{t("remove")}</button>
            {/if}
          </div>
        {:else if row.default}<span>{t("common.default")}</span>{/if}
      {/if}
    </li>
  {/each}</ul>{/each}
{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}

</section>