<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";

  let {
    slug,
    actorRole,
    changed,
    cancel,
  }: { slug: string; actorRole: number; changed: () => void; cancel: () => void } = $props();
  let email = $state("");
  let role = $state(15);
  let sending = $state(false);
  let result = $state<"sent" | "error" | null>(null);
  const path = $derived("/api/workspaces/" + encodeURIComponent(slug) + "/invitations/");
  let extra = $state<{ email: string; role: number }[]>([]);
  type Invitation = { email: string; url: string };
  let invitations = $state<Invitation[]>([]),
    copied = $state("");
  async function copyLink(link: Invitation, event: MouseEvent) {
    try {
      await navigator.clipboard.writeText(link.url);
      copied = link.email;
    } catch {
      const input = (event.currentTarget as HTMLElement).parentElement?.querySelector("input");
      input?.focus();
      input?.select();
    }
  }
  const roles = [
    [5, "guest"],
    [15, "member"],
    [20, "admin"],
  ] as const;

  async function submit(event: SubmitEvent) {
    event.preventDefault();
    if (sending) return;
    sending = true;
    result = null;
    invitations = [];
    copied = "";
    try {
      const response = await apiRequest("web", path, "POST", { emails: [{ email, role }, ...extra] });
      invitations = (response?.invite_links || []).flatMap((record: Invitation) => {
        const url = new URL(record.url, location.origin);
        return url.origin === location.origin ? [{ email: record.email, url: url.href }] : [];
      });
      changed();
      extra = [];
      result = "sent";
      email = "";
    } catch {
      result = "error";
    } finally {
      sending = false;
    }
  }
</script>
<form onsubmit={submit} aria-busy={sending}>
  <div><h2>{t("workspace_settings.settings.members.modal.title")}</h2><p>{t("workspace_settings.settings.members.modal.description")}</p></div>
  <div class="invite-line"><input type="email" aria-label={t("email")} placeholder="name@company.com" name="invite_email" bind:value={email} required/>
    <select aria-label={t("role")} bind:value={role} name="role">{#each roles as [value,key]}{#if value<=actorRole}<option {value}>{t("role_details."+key+".title")}</option>{/if}{/each}</select></div>
  {#each extra as invite,i}<div class="invite-line"><input type="email" aria-label={t("email")} placeholder="name@company.com" bind:value={invite.email} required/><select aria-label={t("role")} bind:value={invite.role}>{#each roles as [value,key]}{#if value<=actorRole}<option {value}>{t("role_details."+key+".title")}</option>{/if}{/each}</select><button type="button" onclick={()=>extra.splice(i,1)} aria-label={t("remove")}>×</button></div>{/each}
  {#if result==="sent"}<p role="status">{t("success")}</p>{:else if result==="error"}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  {#each invitations as link (link.email)}
    <div class="invitation-link">
      <label>{link.email}<input value={link.url} name="invitation_link" readonly onfocus={e=>e.currentTarget.select()}/></label>
      <button type="button" onclick={e=>copyLink(link,e)}>{t(copied===link.email?"common.copied":"copy_link")}</button>
    </div>
  {/each}
  <div class="modal-actions"><button class="invite-another" type="button" onclick={()=>extra.push({email:"",role:15})}>＋ {t("common.add_more")}</button><button type="button" onclick={cancel}>{t("cancel")}</button><button type="submit" class="people-primary" disabled={sending}>{t(sending?"submitting":"workspace_settings.settings.members.modal.button")}</button></div>
</form>
