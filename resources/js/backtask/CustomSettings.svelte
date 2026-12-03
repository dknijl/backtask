<script lang="ts">
 import {onMount,tick} from "svelte";
 import {apiRequest,ApiValidationError} from "../auth/client";
 import {t} from "../surface";
 import {at,type Catalog,type CustomField,type CustomKind} from "./attributes";
 let {base,project,scope,catalog,reload}:{base:string;project:string;scope:string;catalog:Catalog;reload:()=>Promise<void>}=$props();
 let draft=$state<CustomField>(),options=$state(""),error=$state(""),busy=$state(false),removing=$state(""),nameInput=$state<HTMLInputElement>(null!);
 let projects=$state<{id:string;name:string;member_role:number}[]>([]),source=$state(""),sourceId=$state(""),sourceFields=$state<CustomField[]>([]);
 const kinds:CustomKind[]=["text","paragraph","number","date","select","multiple","checkbox","radio"];
 const choice=(kind:CustomKind)=>["select","multiple","checkbox","radio"].includes(kind);
 onMount(()=>{if(catalog.may_manage)void apiRequest("web",scope+"/projects/").then(rows=>projects=rows.filter((p:{id:string;member_role:number})=>p.id!==project&&p.member_role>=15)).catch(()=>error=at("fetchError"))});
 async function begin(row?:CustomField){draft=row?JSON.parse(JSON.stringify(row)):{id:"",name:"",kind:"text",required:false,position:0,type_ids:[],options:[],description:""};options=draft!.options.join("\n");error="";await tick();nameInput?.focus();}
 async function mutate(url:string,method:string,data?:Record<string,unknown>){
    if(busy)return;busy=true;error="";
    try{await apiRequest("web",url,method,data);await reload();draft=undefined;removing="";}
    catch(e){error=e instanceof ApiValidationError&&e.message==="attribute_in_use"?at("inUse"):at("error");}finally{busy=false;}
 }
 async function save(){if(!draft)return;const {id,...data}=draft;await mutate(base+"custom-fields/"+(id?id+"/":""),id?"PATCH":"POST",{...data,options:choice(draft.kind)?options.split(/\r?\n/).map(x=>x.trim()).filter(Boolean):[]});}
 async function selectSource(id:string){source=id;sourceId="";sourceFields=[];if(!id)return;try{const data=await apiRequest("web",scope+"/projects/"+id+"/backtask-attributes/custom-fields/");if(source===id)sourceFields=data.items;}catch{error=at("fetchError");}}
</script>
<div class="custom-settings">
 {#if error}<p role="alert">{error}</p>{/if}
 {#if catalog.may_manage && !draft}<button onclick={()=>begin()}>{t("add")}</button>{/if}
 {#if draft}<form onsubmit={e=>{e.preventDefault();void save()}}>
   <label>{t("name")}<input name="custom_name" bind:this={nameInput} bind:value={draft.name} required maxlength="255"/></label>
   <label>{at("fieldKind")}<select name="custom_kind" bind:value={draft.kind}>{#each kinds as kind}<option value={kind}>{at(kind)}</option>{/each}</select></label>
   <label>{t("description")}<textarea bind:value={draft.description}></textarea></label>
   <label>{at("order")}<input type="number" min="0" required bind:value={draft.position}/></label>
   <label><input type="checkbox" name="custom_required" bind:checked={draft.required}/>{at("required")}</label>
   {#if choice(draft.kind)}<label>{at("options")}<textarea required name="custom_options" bind:value={options}></textarea></label>{/if}
   {#if catalog.types.length}<fieldset><legend>{at("applies")}</legend>{#each catalog.types as row}<label><input type="checkbox" name="custom_type" value={row.id} checked={draft.type_ids.includes(row.id)} onchange={e=>{if(draft)draft.type_ids=e.currentTarget.checked?[...draft.type_ids,row.id]:draft.type_ids.filter(id=>id!==row.id)}}/>{row.name}</label>{/each}</fieldset>{/if}
   <div><button type="submit" disabled={busy}>{t("save")}</button> <button type="button" onclick={()=>draft=undefined}>{t("cancel")}</button></div>
 </form>{/if}
 {#each catalog.custom_fields as row(row.id)}
  <article><div><strong>{row.name}</strong> · {at(row.kind)} {row.required?"*":""}<small>{row.description}</small></div>
    {#if catalog.may_manage}{#if removing===row.id}<button onclick={()=>mutate(base+"custom-fields/"+row.id+"/","DELETE")}>{at("confirm")}</button><button onclick={()=>removing=""}>{t("cancel")}</button>
    {:else}<button onclick={()=>begin(row)}>{t("edit")}</button><button onclick={()=>removing=row.id}>{t("delete")}</button>{/if}{/if}
  </article>{:else}<p>{at("empty")}</p>{/each}
 {#if catalog.may_manage && projects.length}<details><summary>{at("copy")}</summary><label>{t("project")}<select value={source} onchange={e=>selectSource(e.currentTarget.value)}><option value=""></option>{#each projects as row}<option value={row.id}>{row.name}</option>{/each}</select></label>
 <label>{at("custom")}<select bind:value={sourceId}><option value=""></option>{#each sourceFields as row}<option value={row.id}>{row.name}</option>{/each}</select></label>
 <button disabled={busy||!sourceId} onclick={()=>mutate(base+"custom-fields/","POST",{source_project_id:source,source_field_id:sourceId})}>{at("copy")}</button></details>{/if}
</div>
<style>form,details[open]{display:grid;gap:9px;max-width:550px;padding:12px 0}label{display:grid;gap:2px}fieldset label,label:has([type=checkbox]){display:flex;gap:5px}button,input,select,textarea{font:inherit;color:inherit;border:1px solid var(--border-subtle);border-radius:4px;background:var(--bg-canvas);padding:5px 8px}button{cursor:pointer}article{display:flex;gap:10px;align-items:center;border-bottom:1px solid var(--border-subtle);padding:12px 0}article div{flex:1}small{display:block;color:var(--txt-secondary)}</style>
