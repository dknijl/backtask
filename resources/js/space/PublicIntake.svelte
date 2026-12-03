<script lang="ts">
  import { apiRequest, type Account } from "../auth/client";
  import { t } from "../surface";
  import IssuePriority from "../issues/IssuePriority.svelte";
  import RichEditor from "../issues/RichEditor.svelte";
  import { supportsHtml } from "../issues/rich-text";
  import { highlightCode } from "../markdown/highlight";

  type Entry = { id:string; name:string; description_html:string; description_rendered:string; priority:string; submitted_by:string;
    sequence_id:number; can_edit_description:boolean; issue_intake:{id:string;status:number}[] };
  let { anchor, intake, viewer, spacePath }:{anchor:string;intake:string;viewer:Account|null;spacePath:string}=$props();
  const path=$derived("/api/public/anchor/"+encodeURIComponent(anchor)+"/intakes/"+encodeURIComponent(intake)+"/intake-issues/");
  const signIn=$derived(spacePath.replace(/\/$/,"")+"/?"+new URLSearchParams({next_path:location.pathname+location.search}));
  const statusNames:Record<number,string>={"-2":"pending","-1":"declined",0:"snoozed",1:"accepted",2:"duplicate"};
  let revision=$state(0), dialog=$state<HTMLDialogElement>();
  const entries=$derived.by(()=>{void revision; return viewer ? apiRequest("space",path) as Promise<Entry[]> : null;});
  let selected=$state<Entry|null>(null), removing=$state(false), name=$state(""), description=$state(""), priority=$state("low"),
    busy=$state(false), error=$state("");
  let openEditor=$state(0), canDescribe=$state(false);
  function open(row:Entry|null, withdraw=false) {
    selected=row;
    name=row?.name ?? "";
    description=row?.description_html ?? "";
    canDescribe=!row || (row.can_edit_description && supportsHtml(description));
    openEditor++;
    priority=row?.priority ?? "low";
    removing=withdraw;
    error="";
    dialog?.showModal();
  }
  async function submit(event:SubmitEvent) {
    event.preventDefault();
    if (busy) return;
    busy=true; error="";
    try {
      const detail=selected ? path+encodeURIComponent(selected.issue_intake[0].id)+"/" : path;
      if (removing) {
        await apiRequest("space",detail,"DELETE");
      } else {
        const issue:Record<string,string>={name};
        if (!selected) issue.priority=priority;
        if (canDescribe && description !== (selected?.description_html ?? "")) issue.description_html=description;
        await apiRequest("space",detail,selected?"PATCH":"POST",{issue});
      }
      revision++;
      dialog?.close();
    } catch { error=t("something_went_wrong_please_try_again"); }
    finally { busy=false; }
  }
</script>

<section class="public-intake" aria-label={t("inbox_issue.label")}>
  <header><h2>{t("inbox_issue.label")}</h2>{#if viewer}<button class="primary" onclick={()=>open(null)}>{t("inbox_issue.modal.title")}</button>{/if}</header>
  {#if !viewer}<p>{t("intake_description")}</p><a href={signIn}>{t("sign_in")}</a>
  {:else}
    {#await entries}<p role="status">{t("loading")}</p>{:then items}
      {#each items ?? [] as row (row.id)}
        <article data-submission={row.issue_intake[0].id}>
          <header><strong>{row.name}</strong><small>{t("inbox_issue.status."+statusNames[row.issue_intake[0].status]+".title")}</small></header>
          {#if row.description_rendered}<div class="issue-prose tiptap" use:highlightCode>{@html row.description_rendered}</div>{/if}
          <footer><span><IssuePriority priority={row.priority}/> {t(row.priority)}</span>
            {#if viewer.id===row.submitted_by}<button onclick={()=>open(row)}>{t("edit")}</button><button onclick={()=>open(row,true)}>{t("delete")}</button>{/if}
          </footer>
        </article>
      {:else}<p>{t("inbox_issue.empty_state.sidebar_open_tab.title")}</p>{/each}
    {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
  {/if}
  <dialog bind:this={dialog} aria-labelledby="public-intake-dialog-title">
    <form onsubmit={submit}>
      <h2 id="public-intake-dialog-title">{t(removing?"inbox_issue.modals.delete.title":selected?"edit":"inbox_issue.modal.title")}</h2>
      {#if removing}<p>{t("inbox_issue.modals.delete.content",{value:name})}</p>
      {:else}
        <label>{t("name")}<input name="name" bind:value={name} required maxlength="255"/></label>
        {#if canDescribe}<div><span>{t("description")}</span>{#key openEditor}<RichEditor initial={selected?.description_html ?? ""} name="description" label={t("description")} changed={html=>description=html}/>{/key}</div>
        {:else if selected?.description_rendered}<div class="issue-prose tiptap" use:highlightCode>{@html selected.description_rendered}</div>{/if}
        {#if !selected}<label>{t("priority")}<select name="priority" bind:value={priority}>{#each ["none","low","medium","high","urgent"] as value (value)}
          <option {value}>{t(value)}</option>{/each}</select></label>{/if}
      {/if}
      {#if error}<p role="alert">{error}</p>{/if}
      <footer><button type="button" disabled={busy} onclick={()=>dialog?.close()}>{t("cancel")}</button>
        <button type="submit" disabled={busy}>{t(removing?"delete":"save")}</button></footer>
    </form>
  </dialog>
</section>
<style>
  .public-intake{margin:2rem auto;padding:0 1.25rem;max-width:64rem;color:var(--space-text,inherit)}
  header,footer{display:flex;align-items:center;gap:1rem;flex-wrap:wrap}h2{font-size:1.2rem}header{justify-content:space-between}
  article{padding:1rem 0;border-bottom:1px solid var(--border-subtle,#ddd)}small,footer span{color:var(--text-tertiary,#687181)}
  footer span{display:inline-flex;align-items:center;gap:.4rem;margin-right:auto}
  button,a{font:inherit;cursor:pointer}button{border:1px solid var(--border-subtle,#ddd);border-radius:5px;background:transparent;color:inherit;padding:.35rem .7rem}
  .primary,button[type=submit]{background:var(--bg-accent-primary,#3565db);color:#fff;border-color:transparent}
  dialog{border:1px solid var(--border-subtle,#ddd);border-radius:.65rem;padding:1.25rem;max-width:calc(100vw - 2rem);width:27rem;background:var(--bg-canvas,#fff);color:var(--text-primary,#252933)}
  dialog::backdrop{background:#14172455}form{display:grid;gap:1rem}form h2{margin:0}label{display:grid;gap:.35rem}input,select{font:inherit;color:inherit;background:transparent;border:1px solid var(--border-subtle,#ccc);border-radius:.3rem;padding:.45rem}
  form footer{justify-content:flex-end}
</style>
