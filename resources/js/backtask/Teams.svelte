<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import { bt } from "./text";
  import { label, type Named } from "./files";
  type Team = Named & { description:string; members:string[]; projects:string[] };
  type Directory = {teams:Team[]; members:Named[]; projects:Named[]};
  let {slug, mayWrite}: {slug:string; project?:string; mayWrite:boolean} = $props();
  const api = $derived("/api/workspaces/"+encodeURIComponent(slug)+"/backtask-teams/");
  let revision=$state(0), query=$state(""), chosen=$state<Team|null>(null), name=$state(""), description=$state("");
  let members=$state<string[]>([]), projects=$state<string[]>([]), deleting=$state(false), busy=$state(false), error=$state("");
  let dialog=$state<HTMLDialogElement>();
  const data=$derived.by(()=>{void revision;return apiRequest("web",api) as Promise<Directory>});
  function open(team:Team|null, remove=false) {
    chosen=team;name=team?.name ?? "";description=team?.description ?? "";members=[...(team?.members??[])];projects=[...(team?.projects??[])];
    deleting=remove;error="";dialog?.showModal();
  }
  async function save(event:SubmitEvent) {
    event.preventDefault();if(busy)return;busy=true;error="";
    try {
      const path = chosen ? api+chosen.id+"/" : api;
      await apiRequest("web",path,deleting ? "DELETE" : chosen ? "PATCH" : "POST",deleting ? undefined : {name,description,members,projects});
      dialog?.close();revision++;
    } catch(e) {
      error = e instanceof Error && e.message.includes("409") ? label("このチーム名は使われています。","This team name is already in use.") : t("something_went_wrong_please_try_again");
    } finally{busy=false}
  }
</script>
<section class="bt-teams"><header><h1>{bt("teams")}</h1>{#if mayWrite}<button class="primary" onclick={()=>open(null)}>{label("チームを作成","Create team")}</button>{/if}</header>
  <input type="search" bind:value={query} placeholder={label("チームを検索","Search teams")} aria-label={label("チームを検索","Search teams")}/>
  {#await data}<p role="status">{t("loading")}</p>{:then roster}
  <div class="team-list">{#each roster.teams.filter(o=>o.name.toLowerCase().includes(query.toLowerCase())) as team (team.id)}
    <article><div><h2>{team.name}</h2>{#if team.description}<p>{team.description}</p>{/if}</div>
      {#if mayWrite}<div class="actions"><button onclick={()=>open(team)}>{t("edit")}</button><button onclick={()=>open(team,true)}>{t("delete")}</button></div>{/if}
      <dl><dt>{t("members")}</dt><dd>{roster.members.filter(person=>team.members.includes(person.id)).map(person=>person.name).join("、") || "—"}</dd>
      <dt>{bt("projects")}</dt><dd>{#each roster.projects.filter(project=>team.projects.includes(project.id)) as project}<a href={"/"+encodeURIComponent(slug)+"/projects/"+project.id+"/"}>{project.name}</a>{:else}—{/each}</dd></dl>
    </article>
  {:else}<p>{label("該当するチームはありません。","No matching teams.")}</p>{/each}</div>
  <dialog bind:this={dialog} aria-labelledby="team-heading" oncancel={event=>{if(busy)event.preventDefault()}}>
    <h2 id="team-heading">{deleting?t("delete"):chosen?t("edit"):label("チームを作成","Create team")}</h2>
    <form onsubmit={save}>
    {#if deleting}<p>{chosen?.name} — {label("チーム経由で参加したメンバーは、そのプロジェクトへのアクセスを失います。","Members with access only through this team will lose access to its projects.")}</p>
    {:else}<label>{t("name")}<input required maxlength="150" bind:value={name}/></label>
      <label>{t("description")}<textarea maxlength="2000" bind:value={description}></textarea></label>
      <fieldset><legend>{t("members")}</legend>{#each roster.members as person}<label><input type="checkbox" value={person.id} bind:group={members}/>{person.name}</label>{/each}</fieldset>
      <fieldset><legend>{label("参加プロジェクト","Project membership")}</legend>
        {#each roster.projects as project}<label><input type="checkbox" value={project.id} bind:group={projects}/>{project.name}</label>{/each}
      </fieldset>
    {/if}{#if error}<p role="alert">{error}</p>{/if}
      <footer><button type="button" disabled={busy} onclick={()=>dialog?.close()}>{t("cancel")}</button><button class="primary" disabled={busy}>{deleting?t("delete"):t("save")}</button></footer>
    </form>
  </dialog>
  {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
</section>
<style>
  .bt-teams{max-width:1000px;margin:auto;padding:28px;color:var(--txt-primary)}header,footer,.actions{display:flex;align-items:center;gap:8px}header{justify-content:space-between;border-bottom:1px solid var(--border-subtle);padding-bottom:18px;margin-bottom:16px}h1{font-size:24px;font-weight:650}h2{font-size:16px;font-weight:600}button,input,textarea{font:inherit;border:1px solid var(--border-subtle);border-radius:5px;padding:6px 9px;background:var(--bg-surface-1);color:inherit}.primary{color:var(--txt-on-color);background:var(--bg-accent-primary)}.team-list article{display:grid;grid-template-columns:1fr auto;gap:10px;padding:18px 0;border-bottom:1px solid var(--border-subtle)}dl{grid-column:1/-1;display:grid;grid-template-columns:auto 1fr;gap:4px 20px;font-size:13px}dt{color:var(--txt-secondary)}dd{margin:0;overflow-wrap:anywhere}dd a{color:var(--txt-accent-primary);margin-inline-end:8px}dialog{margin:auto;width:min(500px,94vw);max-height:85dvh;overflow:auto;border-radius:10px;border:1px solid var(--border-subtle);background:var(--bg-surface-1);color:inherit;padding:20px}dialog::backdrop{background:#0006}dialog form,form>label{display:grid;gap:6px}dialog form{gap:14px;margin-top:14px}fieldset{display:grid;max-height:150px;overflow:auto;gap:4px}fieldset label{display:flex;gap:8px;align-items:center}legend{font-weight:550;margin-bottom:4px}footer{justify-content:flex-end}@media(max-width:640px){.bt-teams{padding:16px}}
</style>
