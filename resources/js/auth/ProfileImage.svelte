<script lang="ts">
  import { untrack } from "svelte";
  import CoverGallery from "../assets/CoverGallery.svelte";
  import { AssetUpload } from "../assets/upload";
  import { apiRequest, type Account } from "./client";
  import { t } from "../surface";
  let { user, avatarOnly = false }: { user: Account; avatarOnly?: boolean } = $props();
  let account = $state(untrack(() => user)),
    target = $state<"USER_AVATAR" | "USER_COVER">("USER_AVATAR");
  let input = $state<HTMLInputElement>(),
    dialog = $state<HTMLDialogElement>(),
    pending = $state(false),
    error = $state("");
  const path = "/api/assets/v2/user-assets/";
  const current = $derived(target === "USER_AVATAR" ? account.avatar_url : account.cover_image_url);
  function open(type: "USER_AVATAR" | "USER_COVER") {
    target = type;
    error = "";
    if (input) input.value = "";
    dialog?.showModal();
  }
  async function selectCover(url: string) {
    account = await apiRequest("web", "/api/users/me/", "PATCH", { cover_image: url, cover_image_asset: null });
  }
  async function apply(remove = false) {
    if (pending || (!remove && !input?.files?.[0])) return;
    pending = true;
    error = "";
    try {
      if (remove) {
        const id = current?.match(/^\/api\/assets\/v2\/static\/([0-9a-f-]+)\/?$/i)?.[1];
        if (id) await apiRequest("web", path + id + "/", "DELETE");
        else
          await apiRequest(
            "web",
            "/api/users/me/",
            "PATCH",
            target === "USER_AVATAR"
              ? { avatar: null, avatar_asset: null }
              : { cover_image: null, cover_image_asset: null }
          );
      } else await new AssetUpload(path, { entity_type: target }, input!.files![0]).submit();
      account = await apiRequest("web", "/api/users/me/");
      dialog?.close();
    } catch {
      error = t("something_went_wrong_please_try_again");
    } finally {
      pending = false;
    }
  }
</script>
{#if avatarOnly}
  <div class="onboard-avatar"><button type="button" onclick={()=>open("USER_AVATAR")} aria-label="Upload profile image">{#if account.avatar_url}<img src={account.avatar_url} alt=""/>{:else}{account.first_name?.[0]||account.email[0]}{/if}</button><button type="button" onclick={()=>open("USER_AVATAR")}>{account.avatar_url?"Change image":"Upload image"}</button></div>
{:else}
  <div class="profile-cover">{#if account.cover_image_url}<img class="cover" src={account.cover_image_url} alt=""/>{/if}
    <div class="profile-cover-row"><button type="button" class="avatar" onclick={()=>open("USER_AVATAR")} aria-label="Upload profile image">{#if account.avatar_url}<img src={account.avatar_url} alt=""/>{:else}{account.first_name?.[0]||account.email[0]}{/if}</button>
    <div><b>{account.first_name} {account.last_name}</b><span>{account.email}</span></div><button class="change-cover" type="button" onclick={()=>open("USER_COVER")}>{t("change_cover")}</button></div>
  </div>
{/if}
<dialog class="profile-dialog" bind:this={dialog}><h2>{target==="USER_AVATAR"?"Upload profile image":t("change_cover")}</h2>
  {#snippet upload()}
    {#if current}<img class="profile-preview" src={current} alt=""/>{/if}
    <form onsubmit={e=>{e.preventDefault();void apply()}}>
      <input type="file" accept="image/*" required bind:this={input}/>
      <div class="profile-actions">
        <button disabled={pending}>{t("file_upload.upload_text")}</button>
        {#if current}<button type="button" disabled={pending} onclick={()=>apply(true)}>{t("remove")}</button>{/if}
        <button type="button" disabled={pending} onclick={()=>dialog?.close()}>{t("cancel")}</button>
      </div>
    </form>
  {/snippet}
  {#if target==="USER_COVER"}
    <CoverGallery select={selectCover} {upload} close={()=>dialog?.close()}/>
  {:else}{@render upload()}{/if}
  {#if error}<p role="alert">{error}</p>{/if}
</dialog>
