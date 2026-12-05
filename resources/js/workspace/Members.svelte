<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  import AddMember from "./AddMember.svelte";
  import ProjectMemberDefaults from "./ProjectMemberDefaults.svelte";
  import MemberEmpty from "./MemberEmpty.svelte";
  import PendingInvites from "./PendingInvites.svelte";
  import Icon from "../navigation/Icon.svelte";
  import "../../css/workspace-people.css";
  import InviteForm from "./InviteForm.svelte";

  let {
    slug,
    actor,
    actorRole,
    project,
    canManage,
  }: { slug: string; actor: string; actorRole: number; project?: string; canManage?: boolean } = $props();
  const manage = $derived(canManage ?? actorRole === 20);
  type Member = {
    is_active?: boolean;
    workspace_role?: number;
    id: string;
    created_at?: string;
    role: number;
    member: {
      id: string;
      email?: string;
      display_name: string;
      first_name?: string;
      last_name?: string;
      avatar_url?: string;
      last_login_medium?: string;
    };
  };
  const path = $derived(
    "/api/workspaces/" +
      encodeURIComponent(slug) +
      (project ? "/projects/" + encodeURIComponent(project) : "") +
      "/members/"
  );
  const roles = [
    [5, "guest"],
    [15, "member"],
    [20, "admin"],
  ] as const;
  let revision = $state(0);
  let busy = $state(false);
  let removing = $state("");
  let leaving=$state(false),leaveError=$state(""),leaveName=$state(""),confirmation=$state("");
  async function showLeave(){
    leaving=true;confirmation="";leaveName="";leaveError="";
    try{const parent=await apiRequest("web",path.slice(0,-"members/".length));leaveName=parent.name;}
    catch{leaveError=t("something_went_wrong_please_try_again")}
  }
  async function leave(){
    if(busy || !leaveName || (!project && confirmation!==leaveName))return;busy=true;leaveError="";
    try{await apiRequest("web",path+"leave/","POST",{});location.assign(project?"/"+encodeURIComponent(slug)+"/projects/":"/")}
    catch(reason){leaveError=reason instanceof Error ? reason.message : t("something_went_wrong_please_try_again")}
    finally{busy=false}
  }

  let error = $state(false);
  const members = $derived.by((): Promise<Member[]> => {
    void revision;
    return apiRequest("web", path).then((rows: Member[]) => rows.filter((row) => row.is_active !== false));
  });

  async function update(id: string, role?: number) {
    if (busy) return;
    busy = true;
    error = false;
    try {
      await apiRequest(
        "web",
        path + encodeURIComponent(id) + "/",
        role === undefined ? "DELETE" : "PATCH",
        role === undefined ? undefined : { role }
      );
      removing = "";
      revision++;
    } catch {
      error = true;
      revision++;
    } finally {
      busy = false;
    }
  }

  let query = $state(""),
    searchOpen = $state(false),
    filter = $state<number[]>([]);
  let dialog = $state<HTMLDialogElement>(),
    existing = $state(false),
    inviteRevision = $state(0);
  let ascending = $state(true),
    sort = $state<"name" | "display" | "email" | "role" | "date">("name");
  function field(row: Member, key: typeof sort) {
    return key === "name"
      ? [row.member.first_name, row.member.last_name].filter(Boolean).join(" ")
      : key === "display"
        ? row.member.display_name
        : key === "email"
          ? row.member.email || ""
          : key === "role"
            ? String(row.role).padStart(2, "0")
            : row.created_at || "";
  }
  function listed(rows: Member[]) {
    const term = query.trim().toLowerCase();
    return rows
      .filter(
        (row) =>
          (!filter.length || filter.includes(row.role)) &&
          [field(row, "name"), row.member.display_name, row.member.email].join(" ").toLowerCase().includes(term)
      )
      .sort(
        (a, b) =>
          (field(a, sort).localeCompare(field(b, sort)) ||
            a.member.display_name.localeCompare(b.member.display_name)) * (ascending ? 1 : -1)
      );
  }
  function order(key: typeof sort) {
    ascending = sort === key ? !ascending : true;
    sort = key;
  }
  const columns = [
    ["name", "project_members.full_name"],
    ["display", "display_name"],
    ["email", "email"],
    ["role", "role"],
  ] as const;
  let dialogRevision = $state(0);
  function showAdd() {
    existing = false;
    dialogRevision++;
    dialog?.showModal();
  }
</script>
<svelte:head><title>{t("members")} · Backtask</title></svelte:head>
<div class="workspace-people">
{#await members}<p role="status">{t("loading_members")}</p>
{:then rows}
  {#if project}<h1>{t("members")}</h1><ProjectMemberDefaults path={path.slice(0,-"members/".length)} members={rows} {manage}/>{/if}
  <header class="people-heading"><div>{#if project}<h2>{t("members")}</h2>{:else}<h1>{t("workspace_settings.settings.members.title")} <small>{rows.length}</small></h1><p>{t("workspace_settings.settings.members.description")}</p>{/if}</div>
    <div class="people-actions">{#if searchOpen}<input type="search" aria-label={t("search")} placeholder={t("search")} bind:value={query}/>{/if}
      <button type="button" class="compact" aria-label={t("search")} aria-expanded={searchOpen} onclick={()=>{searchOpen=!searchOpen;if(!searchOpen)query=""}}><Icon name="Search"/></button>
      <details><summary>{t("common.filters")} ﹀</summary><fieldset>{#each roles as [value,key]}<label><input type="checkbox" {value} bind:group={filter}/>{t("role_details."+key+".title")}</label>{/each}</fieldset></details>
      {#if manage}<button type="button" class="people-primary" data-member-add onclick={showAdd}>{t("workspace_settings.settings.members.add_member")}</button>{/if}
    </div></header>
  {@const visible=listed(rows)}
  {#if visible.length}
    <div class="people-table"><table><thead><tr>{#each columns as [key,label]}<th scope="col"><button onclick={()=>order(key)}>{t(label)} <span aria-hidden="true">⌄</span></button></th>{/each}
      {#if !project && actorRole>5}<th>{t("instance_settings.authentication")}</th><th><button onclick={()=>order("date")}>{t("project_members.joining_date")}</button></th>{/if}
      <th aria-label={t("power_k.group_titles.actions")}></th></tr></thead><tbody>
      {#each visible as row (row.id)}
        <tr class="member-row"><td><span class="people-avatar">{#if row.member.avatar_url}<img src={row.member.avatar_url} alt=""/>{:else}{(row.member.first_name||row.member.display_name||"?").slice(0,1).toUpperCase()}{/if}</span>{field(row,"name")}</td>
        <td>{row.member.display_name}</td><td>{row.member.email || "—"}</td><td>
          {#if manage && actor!==row.member.id && (actorRole===20 || row.role!==20)}
          <select aria-label={t("role")} value={row.role} disabled={busy} onchange={e=>update(row.id,Number(e.currentTarget.value))}>
            {#each roles as [value,key]}<option {value} disabled={actorRole!==20 && value===20 || Boolean(project && row.workspace_role!==15 && row.workspace_role!==value)}>{t("role_details."+key+".title")}</option>{/each}</select>
          {:else}{t("role_details."+(roles.find(([value])=>value===row.role)?.[1]??"guest")+".title")}{/if}
        </td>
        {#if !project && actorRole>5}<td>{row.member.last_login_medium || "—"}</td><td>{row.created_at?new Date(row.created_at).toLocaleDateString("en-US",{month:"short",day:"2-digit",year:"numeric"}):"—"}</td>{/if}
        <td>{#if actor===row.member.id}<button class="secondary" onclick={showLeave}>{t(project?"leave_project":"workspace_settings.settings.members.leave_title")}</button>
          {:else if manage && (actorRole===20 || row.role!==20)}
          {#if removing===row.id}<button disabled={busy} onclick={()=>update(row.id)}>{t("confirm")}</button><button disabled={busy} onclick={()=>removing=""}>{t("cancel")}</button>
          {:else}<button title={t("remove")} aria-label={t("remove")} disabled={busy} onclick={()=>removing=row.id}>×</button>{/if}
        {/if}</td></tr>
      {/each}</tbody></table></div>
  {:else}<div class="people-empty"><MemberEmpty/><strong>{t("no_matching_members")}</strong></div>{/if}
  {#if manage}<dialog class="people-dialog" bind:this={dialog} aria-label={t("add_member")}>
    {#key dialogRevision}
    {#if project || existing}<AddMember {slug} {path} {project} {actorRole} members={rows.map(row=>row.member.id)} added={()=>{dialog?.close();revision++}} cancel={()=>dialog?.close()}/>
    {:else}<InviteForm {slug} {actorRole} changed={()=>inviteRevision++} cancel={()=>dialog?.close()}/>
    <button class="existing-member" onclick={()=>existing=true}>{t("common.add_existing")}</button>{/if}
    {/key}
  </dialog>{/if}
  {#if !project && manage}<PendingInvites path={"/api/workspaces/"+encodeURIComponent(slug)+"/invitations/"} revision={inviteRevision} revoked={()=>inviteRevision++}/>{/if}
{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
{#if error}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</div>

{#if leaving}<ProjectDialog title={t(project?"leave_project":"workspace_settings.settings.members.leave_title")} close={()=>leaving=false}><div class="sidebar-options">
  <p>{project?t("project_settings.general.leave_project.confirm_description",{projectName:leaveName}):t("workspace_settings.settings.members.leave_confirmation")}</p>
  {#if !project}<label>{t("workspace_settings.settings.members.leave_input_label")}<strong>{leaveName}</strong><input name="leave_confirmation" bind:value={confirmation} autocomplete="off"/></label>{/if}
  {#if leaveError}<p role="alert">{leaveError}</p>{/if}<button class="secondary" disabled={busy} onclick={()=>leaving=false}>{t("cancel")}</button>
  <button disabled={busy || !leaveName || (!project && confirmation!==leaveName)} onclick={leave}>{t("confirm")}</button></div></ProjectDialog>{/if}
