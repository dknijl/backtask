<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  let { slug, projectId, spacePath, expanded=false }: { slug: string; projectId: string; spacePath: string; expanded?: boolean } = $props();
  const path = $derived(
    "/api/workspaces/" +
      encodeURIComponent(slug) +
      "/projects/" +
      encodeURIComponent(projectId) +
      "/project-deploy-boards/"
  );
  const features = [
    ["is_comments_enabled", "comments"],
    ["is_votes_enabled", "issue.vote.title"],
    ["is_reactions_enabled", "common.actions.add_reaction"],
  ] as const;
  type Feature = (typeof features)[number][0];
  type Board = { id?: string; anchor?: string; intake?: string|null } & Partial<Record<Feature, boolean>>;
  let board = $state<Board | null>(null);
  let intake = $state<{id:string;name:string}|null>(null);
  let busy = $state(false),
    failed = $state(false);

  async function load() {
    busy = true;
    failed = false;
    try {
      const projectPath=path.slice(0,-"project-deploy-boards/".length);
      const [published, project]=await Promise.all([apiRequest("web",path),apiRequest("web",projectPath)]);
      board=published;
      intake=project.intake_view ? await apiRequest("web",projectPath+"intakes/") : null;
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
  async function setFeature(feature: Feature) {
    if (busy || !board?.id) return;
    busy = true;
    failed = false;
    try {
      board = await apiRequest("web", path + encodeURIComponent(board.id) + "/", "PATCH", { [feature]: !board[feature] });
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
  async function toggleIntake() {
    if (!board?.id || !intake || busy) return;
    busy=true;
    failed=false;
    try {
      board=await apiRequest("web",path+encodeURIComponent(board.id)+"/","PATCH",{intake:board.intake ? null : intake.id});
    } catch { failed=true; } finally { busy=false; }
  }
  async function toggle() {
    if (busy || !board) return;
    busy = true;
    failed = false;
    try {
      if (board.id) {
        await apiRequest("web", path + encodeURIComponent(board.id) + "/", "DELETE");
        board = {};
      } else {
        board = await apiRequest("web", path, "POST", {});
      }
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>
<details open={expanded} ontoggle={e => { if (e.currentTarget.open && !busy) void load(); }}>
  <summary>{t("publish_project")}</summary>
  {#if board}
    <button type="button" role="switch" aria-checked={Boolean(board.id)} disabled={busy} onclick={toggle}>{t("publish")}</button>
    {#if board.id}
      {#if intake}<button type="button" class="secondary" role="switch" data-board-feature="intake" aria-checked={Boolean(board.intake)}
        disabled={busy} onclick={toggleIntake}>{t("inbox_issue.label")}</button>{/if}
      {#each features as [key,label] (key)}
        <button type="button" class="secondary" role="switch" data-board-feature={key} aria-checked={Boolean(board[key])} disabled={busy} onclick={()=>setFeature(key)}>{t(label)}</button>
      {/each}
    {/if}
    {#if board.anchor}<a href={spacePath.replace(/\/$/, "") + "/issues/" + encodeURIComponent(board.anchor) + "/"}>{t("preview")}</a>{/if}
  {:else if busy}<p role="status">{t("loading")}</p>{/if}
  {#if failed}
    <p role="alert">{t("something_went_wrong_please_try_again")}</p>
    <button type="button" onclick={load}>{t("common.retry")}</button>
  {/if}
</details>
