<script lang="ts">
  import Configuration from "./Configuration.svelte";
  import CustomSettings from "./CustomSettings.svelte";
  import {onMount,tick} from "svelte";
  import {apiRequest,ApiValidationError} from "../auth/client";
  import {t} from "../surface";
  import {at,type AttributeKind,type Catalog,type Attribute} from "./attributes";
  let {slug,project}:{slug:string;project:string}=$props();
  const base=$derived("/api/workspaces/"+encodeURIComponent(slug)+"/projects/"+project+"/backtask-attributes/");
  const choices:AttributeKind[]=["types","categories","versions"];
  let custom=$state(false),configuration=$state(false);
  let kind=$state<AttributeKind>("types"),catalog=$state<Catalog>(),edit=$state<Attribute>(),removing=$state(""),busy=$state(false),error=$state("");
  let nameInput=$state<HTMLInputElement>(null!);
  async function load(){catalog=await apiRequest("web",base);}
  onMount(()=>{void load().catch(()=>error=at("fetchError"))});
  function select(next:AttributeKind){configuration=false;custom=false;kind=next;edit=undefined;removing="";error="";}
  async function begin(row?:Attribute){edit=row?{...row}:{id:"",name:"",position:(catalog?.[kind].at(-1)?.position??-1)+1,color:"#4677b8"};error="";await tick();nameInput?.focus();}
  async function save(){
    if(!edit || busy)return;busy=true;error="";
    const fields={name:edit.name.trim(),position:edit.position,...(kind==="types"?{color:edit.color,title_template:edit.title_template||"",body_template:edit.body_template||""}
      :kind==="versions"?{start_date:edit.start_date||null,due_date:edit.due_date||null,description:edit.description||"",archived:!!edit.archived}:{})};
    try{await apiRequest("web",base+kind+"/"+(edit.id?edit.id+"/":""),edit.id?"PATCH":"POST",fields);await load();edit=undefined;}
    catch{error=at("error");}finally{busy=false;}
  }
  async function remove(){
    if(!removing||busy)return;busy=true;error="";
    try{await apiRequest("web",base+kind+"/"+removing+"/","DELETE");await load();removing="";}
    catch(e){error=e instanceof ApiValidationError && e.message==="attribute_in_use"?at("inUse"):at("error");}finally{busy=false;}
  }
  const heading=(k:AttributeKind)=>at(k==="versions"?"versionsTab":k);
</script>
<section class="attribute-settings">
  <h1>{at("title")}</h1>
  <nav aria-label={at("title")}>{#each choices as k}<button type="button" aria-pressed={!configuration&&!custom&&kind===k} onclick={()=>select(k)}>{heading(k)}</button>{/each}<button type="button" aria-pressed={custom} onclick={()=>{configuration=false;custom=true;edit=undefined;error=""}}>{at("custom")}</button>{#if catalog?.may_manage}<button aria-pressed={configuration} onclick={()=>{configuration=true;custom=false;error=""}}>{at("display")}</button>{/if}</nav>
  <h2>{configuration?at("display"):custom?at("custom"):heading(kind)}</h2>
  {#if error}<p role="alert">{error}</p>{/if}
  {#if catalog && configuration}<Configuration {base}/>{:else if catalog && custom}<CustomSettings {catalog} {base} {project} scope={"/api/workspaces/"+encodeURIComponent(slug)} reload={load}/>
  {:else if catalog}
    {#if catalog.may_manage && !edit}<button type="button" onclick={()=>begin()}>{t("add")}</button>{/if}
    {#if edit}<form onsubmit={e=>{e.preventDefault();void save()}}>
      <label>{t("name")}<input name="attribute_name" required maxlength="255" bind:this={nameInput} bind:value={edit.name}/></label>
      <label>{at("order")}<input name="position" required type="number" min="0" bind:value={edit.position}/></label>
      {#if kind==="types"}
        <label>{t("color")}<input name="color" type="color" bind:value={edit.color}/></label>
        <label>{at("titleTemplate")}<input name="title_template" maxlength="255" bind:value={edit.title_template}/></label>
        <label>{at("bodyTemplate")}<textarea name="body_template" rows="4" bind:value={edit.body_template}></textarea></label>
      {:else if kind==="versions"}
        <label>{t("start_date")}<input name="start_date" type="date" max={edit.due_date||undefined} bind:value={edit.start_date}/></label>
        <label>{t("due_date")}<input name="due_date" type="date" min={edit.start_date||undefined} bind:value={edit.due_date}/></label>
        <label>{t("description")}<textarea name="description" rows="3" bind:value={edit.description}></textarea></label>
        <label class="inline"><input name="archived" type="checkbox" bind:checked={edit.archived}/>{at("archive")}</label>
      {/if}
      <div><button type="submit" disabled={busy}>{t("save")}</button> <button type="button" onclick={()=>edit=undefined}>{t("cancel")}</button></div>
    </form>{/if}
    {#each catalog[kind] as row(row.id)}<article>
      <span class="marker" style:background={row.color||"var(--bt-accent)"}></span>
      <div class="attr"><strong>{row.name}</strong>
        {#if row.title_template}<p>{row.title_template}</p>{/if}
        {#if kind==="versions"}{#if row.archived}<small>{at("archive")}</small>{/if}{#if row.start_date||row.due_date}<small>{row.start_date||"…"} – {row.due_date||"…"}</small>{/if}
          {#if row.description}<p>{row.description}</p>{/if}
          <a data-plane-nav href={"/"+encodeURIComponent(slug)+"/projects/"+project+"/issues/?milestone_ids="+row.id}>{at("progress")} {row.progress?.completed??0} / {row.progress?.total??0}</a>
        {/if}
      </div>
      {#if catalog.may_manage}
        {#if removing===row.id}<button disabled={busy} onclick={remove}>{at("confirm")}</button><button onclick={()=>removing=""}>{t("cancel")}</button>
        {:else}<button aria-label={row.name+" "+t("edit")} onclick={()=>begin(row)}>{t("edit")}</button><button aria-label={row.name+" "+t("delete")} onclick={()=>{removing=row.id;error=""}}>{t("delete")}</button>{/if}
      {/if}
    </article>{:else}<p>{at("empty")}</p>{/each}
  {:else if !error}<p role="status">{t("loading")}</p>{/if}
</section>
<style>
  .attribute-settings{max-width:880px;padding:clamp(16px,4vw,48px);margin:auto;color:var(--txt-primary)}h1{font-size:24px}h2{font-size:18px;margin:24px 0 14px}nav{display:flex;flex-wrap:wrap;gap:8px}button,input,textarea{font:inherit;color:inherit;background:var(--bg-canvas);border:1px solid var(--border-subtle);border-radius:4px;padding:6px 10px}button{cursor:pointer}button[aria-pressed=true],button[type=submit]{background:var(--bt-accent);color:white}.attr{flex:1;min-width:0}article{display:flex;align-items:center;flex-wrap:wrap;gap:10px;padding:14px 0;border-bottom:1px solid var(--border-subtle)}article small,article a{display:block;color:var(--txt-secondary)}article a{color:var(--bt-accent)}.marker{height:12px;width:12px;border-radius:50%}form{display:grid;gap:10px;max-width:550px;padding:14px 0}label{display:grid;gap:4px}.inline{display:flex}.attr p{margin:5px 0}p[role=alert]{color:var(--txt-danger)}
</style>
