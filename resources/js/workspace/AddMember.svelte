<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";

  let {
    slug,
    path,
    project,
    members,
    added,
    cancel,
    actorRole,
  }: {
    actorRole: number;
    slug: string;
    path: string;
    project?: string;
    members: string[];
    added: () => void;
    cancel: () => void;
  } = $props();
  type Choice = { is_active?: boolean; role: number; member: { id: string; display_name: string; email?: string } };
  const roles = [
    [5, "guest"],
    [15, "member"],
    [20, "admin"],
  ] as const;
  let email = $state(""),
    role = $state(15);
  type Recipient = { member_id: string; role: number; workspaceRole: number };
  const blank = (): Recipient => ({ member_id: "", role: 5, workspaceRole: 5 });
  let recipients = $state<Recipient[]>([blank()]);
  const complete = $derived(project ? recipients.every((person) => person.member_id) : Boolean(email));
  function available(rows: Choice[], recipient: Recipient) {
    return rows.filter(
      (row) =>
        row.is_active !== false &&
        !members.includes(row.member.id) &&
        (actorRole === 20 || row.role !== 20) &&
        !recipients.some((other) => other !== recipient && other.member_id === row.member.id)
    );
  }
  function selectPerson(recipient: Recipient, memberId: string, rows: Choice[]) {
    recipient.member_id = memberId;
    recipient.workspaceRole = rows.find((row) => row.member.id === memberId)?.role ?? 5;
    recipient.role = recipient.workspaceRole;
  }

  let busy = $state(false),
    failed = $state(false),
    finished = $state(false);
  let revision = $state(0);
  const choices = $derived.by((): Promise<Choice[]> | undefined => {
    void revision;
    return project ? apiRequest("web", "/api/workspaces/" + encodeURIComponent(slug) + "/members/") : undefined;
  });

  async function submit(event: SubmitEvent) {
    event.preventDefault();
    if (busy) return;
    busy = true;
    finished = false;
    failed = false;
    try {
      await apiRequest(
        "web",
        path,
        "POST",
        project ? { members: recipients.map(({ member_id, role }) => ({ member_id, role })) } : { email, role }
      );
      recipients = [blank()];
      email = "";
      role = 15;

      finished = true;
      added();
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>
<form onsubmit={submit} aria-busy={busy}>
  {#if project}
    <div><h2>{t("project_settings.members.invite_members.title")}</h2><p>{t("project_settings.members.invite_members.sub_heading")}</p></div>
    {#await choices}<p role="status">{t("loading_members")}</p>
    {:then rows}
      {#each recipients as recipient, i}
        <div class="invite-line">
          <select name="member_id" aria-label={t("members")} required value={recipient.member_id} onchange={e=>selectPerson(recipient,e.currentTarget.value,rows ?? [])}>
            <option value="">Select co-worker</option>
            {#each available(rows ?? [],recipient) as row (row.member.id)}
              <option value={row.member.id}>{row.member.email || row.member.display_name}</option>
            {/each}
          </select>
          <select name="member_role" aria-label={t("role")} bind:value={recipient.role}>
            {#each roles as [value,key]}<option {value} disabled={value > actorRole && value===20 || recipient.workspaceRole!==15 && value!==recipient.workspaceRole}>{t("role_details."+key+".title")}</option>{/each}
          </select>
          {#if recipients.length>1}<button type="button" aria-label={t("remove")} onclick={()=>recipients.splice(i,1)}>×</button>{/if}
        </div>
      {/each}
    {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button type="button" onclick={()=>revision++}>{t("common.retry")}</button>{/await}
  {:else}
    <h2>{t("add_member")}</h2>
    <label>{t("email")}<input type="email" required name="member_email" bind:value={email}/></label>
    <label>{t("role")}<select name="member_role" bind:value={role}>
      {#each roles as [value,key] (value)}<option {value} disabled={actorRole!==20 && value===20}>{t("role_details."+key+".title")}</option>{/each}
    </select></label>
  {/if}
  <div class="modal-actions">
    {#if project}<button class="invite-another" type="button" onclick={()=>recipients.push(blank())}>＋ {t("common.add_more")}</button>{/if}
    <button type="button" onclick={cancel}>{t("cancel")}</button>
    <button class="people-primary" disabled={busy || !complete}>{t(recipients.length>1?"add_members":"add_member")}</button>
  </div>
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  {#if finished}<p role="status">{t("success")}</p>{/if}
</form>
