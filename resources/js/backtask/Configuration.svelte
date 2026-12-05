<script lang="ts">
 import {onMount} from "svelte";
 import {apiRequest} from "../auth/client";
 import {at} from "./attributes";
 import {getUpdateSurface,t,type Boot} from "../surface";
 type Display=NonNullable<Boot["projectDisplay"]>;
 type Change={section:string;name:string;from:unknown;to:unknown};
 type Backup={id:string;created_at:string;restored_at?:string};
 let {base}:{base:string}=$props();
 let display=$state<Display>(),settings=$state<Record<string,unknown>>(),source=$state(""),report=$state<{changes:Change[];confirmation:string}>(),
   busy=$state(false),error=$state(""),status=$state(""),backups=$state<Backup[]>([]),restore=$state("");
 const updateSurface=getUpdateSurface();
 const switches=["wiki_tree","wiki_images","parent_issues","gantt","shared_files"] as const;
 async function load(){
   const [d,c]=await Promise.all([apiRequest("web",base+"display/"),apiRequest("web",base+"configuration/")]);
   display=d;settings=c.settings;backups=c.backups;
 }
 onMount(()=>{void load().catch(()=>error=at("fetchError"))});
 async function run(fn:()=>Promise<void>){if(busy)return;busy=true;error="";status="";try{await fn();}catch{error=at("configError");}finally{busy=false;}}
 async function saveDisplay(event: SubmitEvent) {
   event.preventDefault();
   await run(async () => {
     const saved: Display = await apiRequest("web", base+"display/", "PATCH", display);
     updateSurface({projectDisplay: saved});
     settings = {...settings, display: saved};
     report = undefined;
     status = t("success");
   });
 }
 function exportFile(){
   const url=URL.createObjectURL(new Blob([JSON.stringify(settings,null,2)],{type:"application/json;charset=utf-8"}));
   const a=document.createElement("a");a.href=url;a.download="backtask-project-settings.json";a.click();setTimeout(()=>URL.revokeObjectURL(url),5000);
 }
 async function read(file?:File){if(!file)return;await run(async()=>{if(file.size>2097152)throw new Error("size");source=await file.text();report=undefined;});}
 async function preview(){await run(async()=>{report=await apiRequest("web",base+"configuration/preview/","POST",{settings:JSON.parse(source)});});}
 async function apply(){await run(async()=>{await apiRequest("web",base+"configuration/apply/","POST",{settings:JSON.parse(source),confirmation:report?.confirmation});await load();report=undefined;status=at("applied");});}
 async function recover(id:string){await run(async()=>{await apiRequest("web",base+"configuration/restore/"+id+"/","POST",{});await load();restore="";report=undefined;status=at("restored");});}
</script>
{#if error}<p role="alert">{error}</p>{/if}{#if status}<p role="status">{status}</p>{/if}
{#if display}
 <form onsubmit={saveDisplay}>
   <label>{at("accent")}<input type="color" name="accent" value={display.accent||"#196951"} oninput={e=>{if(display)display.accent=e.currentTarget.value}}/></label>
   {#each switches as key}<label><input name={key} type="checkbox" bind:checked={display[key]}/>{at(key)}</label>{/each}
   <button type="submit" disabled={busy}>{t("save")}</button>
 </form>
 <h3>{at("transfer")}</h3>
 <button onclick={exportFile}>{t("export")}</button>
 <label>{at("settingsFile")}<input type="file" name="settings_file" accept=".json,application/json" onchange={e=>read(e.currentTarget.files?.[0])}/></label>
 <label>{at("settingsJson")}<textarea name="settings_json" rows="5" bind:value={source} oninput={()=>report=undefined}></textarea></label>
 <button disabled={!source.trim()||busy} onclick={preview}>{at("previewConfig")}</button>
 {#if report}<div class="config-diff"><h4>{at("changes")}</h4>{#each report.changes as row}
   <details><summary>{row.section} · {row.name}</summary><pre>{JSON.stringify(row.from,null,2)}</pre><pre>{JSON.stringify(row.to,null,2)}</pre></details>{:else}<p>{at("noChanges")}</p>{/each}
   <button disabled={!report.changes.length||busy} onclick={apply}>{at("applyConfig")}</button></div>{/if}
 {#if backups.length}<h4>{at("backups")}</h4>{#each backups as backup}<article><time>{new Date(backup.created_at).toLocaleString()}</time>
   {#if backup.restored_at}{at("restored")}{:else if restore===backup.id}<button onclick={()=>recover(backup.id)} disabled={busy}>{at("restoreConfig")}</button><button onclick={()=>restore=""}>{t("cancel")}</button>
   {:else}<button onclick={()=>restore=backup.id}>{t("restore")}</button>{/if}</article>{/each}{/if}
{:else if !error}<p role="status">{t("loading")}</p>{/if}
<style>form{display:grid;gap:9px;padding:12px 0}label{display:block;margin:6px 0}label textarea{display:block;width:min(100%,640px)}article{display:flex;gap:10px;align-items:center;padding:6px 0}.config-diff pre{white-space:pre-wrap;overflow-wrap:anywhere}input,textarea,button{font:inherit;color:inherit;border:1px solid var(--border-subtle);border-radius:4px;background:var(--bg-canvas);padding:4px 7px}input[type=checkbox]{margin-right:7px}button{cursor:pointer;justify-self:start}</style>
