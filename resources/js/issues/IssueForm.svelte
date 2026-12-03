<script lang="ts">
  import FilePicker from "../assets/FilePicker.svelte";
  import { fileDrop } from "../assets/file-drop";
  import RichEditor from "./RichEditor.svelte";
  import { supportsHtml } from "./rich-text";
  import { selectionChanged } from "../project/catalog";
  import { getContext,untrack,tick,onDestroy } from "svelte";
  import { apiRequest, ApiValidationError } from "../auth/client";
  import { transferWithProgress } from "../assets/transfer";
  import { AssetUpload } from "../assets/upload";
  import { bt } from "../backtask/text";
  import { t } from "../surface";

  import AttributeFields from "../backtask/AttributeFields.svelte";
  import {selected,changed as attributeChanges,type Attribute,type Selection} from "../backtask/attributes";
  const backtask=getContext<()=>boolean>("backtask-enabled")??(()=>false);
  type Issue = Partial<Selection> & {
    id: string;
    updated_at?: string;
    description_html?: string;
    description_editable?: boolean;
    name: string;
    state_id: string;
    priority: string;
    start_date?: string | null;
    target_date?: string | null;
    assignee_ids?: string[];
    label_ids?: string[];
  };
  let {
    path,
    issue,
    states,
    members,
    labels,
    saved, queued, pendingChanged,
  }: {
    path: string;
    issue?: Issue;
    states: Array<{ id: string; name: string; default?: boolean }>;
    members: Array<{ role: number; member: { id: string; display_name: string; email?: string } }>;
    labels: Array<{ id: string; name: string }>;
    saved: () => void;
    queued?: () => void;
    pendingChanged?: (value:boolean)=>void;
  } = $props();
  const originalDescription = untrack(() => issue?.description_html ?? "<p></p>");
  let description = $state(originalDescription);
  const canEditDescription = $derived(!issue || (issue.description_editable && supportsHtml(originalDescription)));
  const descriptionChanged = $derived(canEditDescription && description !== originalDescription);
  const initial = untrack(() => ({
    name: issue?.name ?? "",
    state_id: issue?.state_id ?? states.find((state) => state.default)?.id ?? states[0]?.id ?? "",
    priority: issue?.priority ?? "none",
    start_date: issue?.start_date ?? "",
    target_date: issue?.target_date ?? "",
  }));
  let draft = $state({ ...initial });
  const originalAssignees = untrack(() => issue?.assignee_ids ?? []);
  let assignees = $state<string[]>([...originalAssignees]);
  const assigneesChanged = $derived(selectionChanged(originalAssignees, assignees));
  const originalLabels = untrack(() => issue?.label_ids ?? []);
  let selectedLabels = $state<string[]>([...originalLabels]);
  const labelsChanged = $derived(selectionChanged(originalLabels, selectedLabels));
  let pending = $state(false), more=$state(false), generation=$state(0), lastCreated=$state(""), showDescription=$state(false);
  const originalAttributes=untrack(()=>selected(issue));
  let attributes=$state(selected(originalAttributes)),editorSeed=$state(originalDescription),lastTemplate="";
  const attrChanges=$derived(attributeChanges(attributes,originalAttributes));
  function applyType(row:Attribute){
    if(issue)return;
    if(!draft.name.trim() || draft.name===lastTemplate) draft.name=row.title_template??"";
    lastTemplate=row.title_template??"";
    if(description===editorSeed && row.body_template){
      const block=document.createElement("p");
      row.body_template.split(/\r?\n/).forEach((line,i)=>{if(i)block.appendChild(document.createElement("br"));block.appendChild(document.createTextNode(line));});
      editorSeed=block.outerHTML;description=editorSeed;showDescription=true;generation++;
    }
  }
  const attributeBase=$derived(path.slice(0,path.indexOf("/issues/")));
  let titleInput=$state<HTMLInputElement>(null!);
  let error = $state(false), stale=$state(false), latest=$state<Issue>();
  let baseVersion=$state(untrack(()=>issue?.updated_at));
  async function reviewLatest(){
    try {latest=await apiRequest("web",path);}
    catch {error=true;}
  }
  const changes = $derived(
    Object.fromEntries(
      Object.entries(draft).filter(([key, value]) => !issue || value !== initial[key as keyof typeof initial])
    )
  );

  let files=$state<File[]>([]),notify=$state<string[]>([]),parent=$state(""),parentSearch=$state(""),status=$state("");
  const uploads=new Map<File,AssetUpload>();
  let uploading=$state<AbortController>(),progress=$state(0);
  const assets=$derived(attributeBase.replace("/api/workspaces/","/api/assets/v2/workspaces/")+"/");
  function addFiles(incoming:File[]) { if (!pending) files=[...files,...incoming]; }
  function discard(file:File){const upload=uploads.get(file);if(upload)void upload.discardUnbound().catch(()=>{});uploads.delete(file);files=files.filter(f=>f!==file)}
  onDestroy(()=>{uploading?.abort();for(const upload of uploads.values())void upload.discardUnbound().catch(()=>{})});
  const parents=$derived.by(async():Promise<{id:string;name:string;sequence_id:number}[]>=>{
    if(!parentSearch.trim() || issue)return [];
    return apiRequest("web",attributeBase+"/search-issues/?"+new URLSearchParams({search:parentSearch,workspace_search:"false"}));
  });
  async function save(event?: SubmitEvent, draftOnly=false) {
    event?.preventDefault();
    if (pending) return;
    pending = true;pendingChanged?.(true);
    error = false;
    try {
      const fields = { ...changes };
      const data = Object.fromEntries(Object.entries(fields).map(([key, value]) => [key, value === "" ? null : value]));
      if(backtask())Object.assign(data,attrChanges);
      if (descriptionChanged) Object.assign(data, { description_html: description });
      if (assigneesChanged) Object.assign(data, { assignee_ids: assignees });
      if (labelsChanged) Object.assign(data, { label_ids: selectedLabels });
      if(issue && baseVersion) Object.assign(data,{base_updated_at:baseVersion});
      if(files.length){
        const ids=[];
        uploading=new AbortController();
        for(const [index,file] of files.entries()){
          status=(index+1)+" / "+files.length+" · "+file.name;
          const task=uploads.get(file)??new AssetUpload(assets,{entity_type:"ISSUE_ATTACHMENT"},file);
          progress=0;uploads.set(file,task);
          ids.push((await task.submit(transferWithProgress(uploading!.signal,n=>progress=n))).id);
        }
        uploading=undefined;
        Object.assign(data,{attachment_ids:ids});
      }
      if(!issue){
        if(parent)Object.assign(data,{parent_id:parent});
        if(notify.length)Object.assign(data,{notify_ids:notify});
      }
      if(draftOnly){
        const project=path.split("/projects/");
        await apiRequest("web",project[0]+"/draft-issues/","POST",{...data,project_id:project[1].split("/")[0]});
        uploads.clear();files=[];saved();return;
      }
      const record = await apiRequest("web", path, issue ? "PATCH" : "POST", data);
      if (!issue && typeof record?.id !== "string") throw new Error("Missing work item ID");
      uploads.clear();files=[];
      if(!issue){notify=[];parent="";parentSearch="";status="";}
      if(!issue && more){
        lastCreated=draft.name;draft={...initial};description=originalDescription;assignees=[];selectedLabels=[];attributes=selected();editorSeed=originalDescription;lastTemplate="";showDescription=false;generation++;
        queued?.();await tick();titleInput?.focus();
      } else saved();
    } catch (reason) {
      stale=reason instanceof ApiValidationError && reason.message==="version_conflict";
      error=!stale && !uploading?.signal.aborted;
      if(stale)latest=undefined;
    } finally {
      pending = false;pendingChanged?.(false);uploading=undefined;status="";
    }
  }
</script>
{#snippet attachmentPicker()}
  <div class="issue-form-full">
    <FilePicker label={t("attachments")} name={issue ? "edit_attachments" : "new_attachments"} disabled={pending} select={addFiles} {files} remove={discard}/>
  {#if status}<p role="status">{status}</p>{/if}
  {#if uploading}<progress max="100" value={progress} aria-label={t("attachments")}></progress><button type="button" onclick={()=>uploading?.abort()}>{t("cancel")}</button>{/if}
  </div>
{/snippet}
<form class="issue-editor" onsubmit={save} aria-busy={pending} use:fileDrop={{enabled:!pending, select:addFiles}}>
  {#if !issue}
  <input class="create-title" bind:this={titleInput} name="name" aria-label={t("issue.title.label")} placeholder={t("title")} required maxlength="255" bind:value={draft.name}/>
  <div class="create-description">
    {#if showDescription}{#key generation}<RichEditor initial={editorSeed} name="description" label={t("description")} changed={html=>description=html}/>{/key}
    {:else}<button type="button" onclick={async()=>{showDescription=true;await tick();titleInput?.form?.querySelector<HTMLElement>('[name=description]')?.focus()}}>{t("common.click_to_add_description")}</button>{/if}
  </div>
  <div class="create-properties">
    {#if backtask()}<AttributeFields base={attributeBase} bind:value={attributes} {applyType}/>{/if}
    <select name="state_id" aria-label={t("state")} bind:value={draft.state_id}>{#each states as state}<option value={state.id}>{state.name}</option>{/each}</select>
    <select name="priority" aria-label={t("priority")} bind:value={draft.priority}>{#each ["none","urgent","high","medium","low"] as value}<option {value}>{t(value)}</option>{/each}</select>
    <details><summary>{t("assignees")} {assignees.length||""}</summary><div>{#each members.filter(row=>row.role>=15) as person}<label><input type="checkbox" name="assignee_ids" value={person.member.id} bind:group={assignees}/>{person.member.display_name}</label>{/each}</div></details>
    {#if labels.length}<details><summary>{t("labels")} {selectedLabels.length||""}</summary><div>{#each labels as label}<label><input type="checkbox" name="label_ids" value={label.id} bind:group={selectedLabels}/>{label.name}</label>{/each}</div></details>{/if}
    <details><summary>{bt("notifyRecipients")} {notify.length||""}</summary><div>{#each members.filter(row=>row.role>=15) as person}<label><input type="checkbox" name="notify_ids" value={person.member.id} bind:group={notify}/>{person.member.display_name}</label>{/each}</div></details>
    <details><summary>{t("common.parent")}</summary><div><input type="search" aria-label={t("common.parent")} bind:value={parentSearch}/>{#await parents then matches}{#each matches as row}<label><input type="radio" name="parent" value={row.id} bind:group={parent}/>{row.name}</label>{/each}{:catch}<span role="alert">{t("something_went_wrong_please_try_again")}</span>{/await}{#if parent}<button type="button" onclick={()=>parent=""}>{t("remove")}</button>{/if}</div></details>
    <div class="create-date-range">
    <details><summary aria-label={t("start_date")+(draft.start_date?" "+draft.start_date:"")}>{draft.start_date||t("start_date")}</summary><div><input aria-label={t("start_date")} name="start_date" type="date" bind:value={draft.start_date} max={draft.target_date||undefined}/></div></details>
    <details><summary aria-label={t("due_date")+(draft.target_date?" "+draft.target_date:"")}>{draft.target_date||t("due_date")}</summary><div><input aria-label={t("due_date")} name="target_date" type="date" bind:value={draft.target_date} min={draft.start_date||undefined}/></div></details>
    </div>
  </div>
  {#if error}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  {@render attachmentPicker()}
  <footer class="create-actions">{#if lastCreated}<span role="status">{lastCreated} ✓</span>{/if}
    <label><input type="checkbox" bind:checked={more}/>{t("create_more")}</label>
    <button type="button" disabled={pending || !draft.name.trim()} onclick={()=>save(undefined,true)}>{t("save_to_drafts")}</button>
    <button class="issue-submit" type="submit" disabled={pending||!draft.name.trim()}>{t("save")}</button>
  </footer>
  {:else}
  {#if backtask()}<AttributeFields base={attributeBase} bind:value={attributes} {applyType}/>{/if}
  <label class="issue-form-full">{t("issue.title.label")} <input name="name" required maxlength="255" bind:value={draft.name} /></label>
  {#if canEditDescription}
    <div class="issue-form-full">
      <span>{t("description")}</span>
      <RichEditor initial={originalDescription} name="description" label={t("description")} changed={html=>description=html}/>
    </div>
  {/if}
  <label>{t("state")} <select name="state_id" required bind:value={draft.state_id}>
    {#each states as state (state.id)}<option value={state.id}>{state.name}</option>{/each}
  </select></label>
  <label>{t("priority")} <select name="priority" bind:value={draft.priority}>
    {#each ["none","urgent","high","medium","low"] as value (value)}<option {value}>{t(value)}</option>{/each}
  </select></label>
  <label class="issue-form-full">{t("assignees")}
    <select name="assignee_ids" multiple bind:value={assignees}>
      {#each members.filter(row => row.role >= 15 || originalAssignees.includes(row.member.id)) as row (row.member.id)}
        <option value={row.member.id}>{row.member.display_name || row.member.email}</option>
      {/each}
      {#each originalAssignees.filter(id => !members.some(row=>row.member.id === id)) as id (id)}
        <option value={id}>{t("unknown_user")}</option>
      {/each}
    </select>
  </label>
  {#if labels.length || originalLabels.length}
    <fieldset class="issue-form-full">
      <legend>{t("labels")}</legend>
      {#each labels as label (label.id)}
        <label class="inline-control"><input name="label_ids" type="checkbox" value={label.id} bind:group={selectedLabels} /> {label.name}</label>
      {/each}
    </fieldset>
  {/if}
  <div class="issue-form-full issue-date-range">
    <label>{t("start_date")} <input type="date" name="start_date" max={draft.target_date || undefined} bind:value={draft.start_date} /></label>
    <label>{t("due_date")} <input type="date" name="target_date" min={draft.start_date || undefined} bind:value={draft.target_date} /></label>
  </div>
  {#if error}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  {@render attachmentPicker()}
  {#if stale}<div class="issue-form-full" role="alert"><p>{bt("conflictReview")}</p>
    {#if latest}<p><strong>{latest.name}</strong> · {states.find(s=>s.id===latest?.state_id)?.name} · {t(latest.priority)} · {latest.target_date||"—"}</p>
      <a href={location.href} target="_blank" rel="noopener noreferrer">{t("common.work_item")}</a>
      <button type="button" onclick={()=>{baseVersion=latest?.updated_at;latest=undefined;stale=false}}>{bt("useVersion")}</button>
    {:else}<button type="button" onclick={reviewLatest}>{bt("compareCurrent")}</button>{/if}
  </div>{/if}
  <button type="submit" class="issue-submit" disabled={pending || stale || !draft.name.trim() || (issue && !descriptionChanged && !assigneesChanged && !labelsChanged && Object.keys(changes).length === 0 && Object.keys(attrChanges).length===0 && !files.length)}>{t(pending ? "saving" : issue ? "save_changes" : "create_work_item")}</button>
  {/if}
</form>
