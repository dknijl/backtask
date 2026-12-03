<script lang="ts">
  import { apiRequest, type Account } from "../auth/client";
  import { t } from "../surface";
  import Comments from "../issues/Comments.svelte";
  import ReactionPicker from "./ReactionPicker.svelte";
  import { reactionEmoji, reactionIdentity } from "./reaction-code";
  type Vote = { actor: string; vote: number };
  type Reaction = { actor: string; reaction: string };
  let {
    path,
    settings,
    issue,
    spacePath,
    viewer,
    compact = false,
    commentRoot,
    anchor,
    readOnly = false,
  }: {
    path: string;
    settings: { is_votes_enabled?: boolean; is_reactions_enabled?: boolean; is_comments_enabled?: boolean };
    issue: { votes?: Vote[]; reactions?: Reaction[]; vote_items?: Vote[]; reaction_items?: Reaction[] };
    spacePath: string;
    viewer: Account | null;
    compact?: boolean;
    commentRoot: string;
    anchor: string;
    readOnly?: boolean;
  } = $props();
  let votes = $state<Vote[]>([]),
    reactions = $state<Reaction[]>([]);
  let busy = $state(false),
    failed = $state(false);
  $effect(() => {
    votes = issue.votes ?? issue.vote_items ?? [];
    reactions = issue.reactions ?? issue.reaction_items ?? [];
  });
  const codes = $derived([
    ...new Map(reactions.map((row) => [reactionIdentity(row.reaction), row.reaction])).values(),
  ]);
  const next = $derived(
    spacePath.replace(/\/$/, "") + "/?" + new URLSearchParams({ next_path: location.pathname + location.search })
  );
  async function vote(actor: string, value: number) {
    if (busy) return;
    busy = true;
    failed = false;
    try {
      const previous = votes.find((row) => row.actor === actor);
      const remove = previous?.vote === value;
      const row = await apiRequest(
        "space",
        path + "votes/",
        remove ? "DELETE" : "POST",
        remove ? undefined : { vote: value }
      );
      votes = votes.filter((v) => v.actor !== actor);
      if (!remove) votes = [...votes, row];
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
  async function react(actor: string, code: string) {
    if (busy) return;
    busy = true;
    failed = false;
    try {
      const existing = reactions.filter(
        (row) => row.actor === actor && reactionIdentity(row.reaction) === reactionIdentity(code)
      );
      if (existing.length) {
        for (const item of existing) {
          await apiRequest("space", path + "reactions/" + encodeURIComponent(item.reaction) + "/", "DELETE");
          reactions = reactions.filter((row) => row !== item);
        }
      } else {
        const row = await apiRequest("space", path + "reactions/", "POST", { reaction: code });
        reactions = [...reactions, row];
      }
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>
<div class:compact class="space-feedback">
  {#if settings.is_votes_enabled}
    <section aria-label={t("issue.vote.title")}>
      <h3>{t("issue.vote.title")}</h3>
      {#each [1,-1] as value (value)}
        {@const count=votes.filter(row=>row.vote===value).length}
        {@const label=t(value===1 ? "issue.vote.upvotes_count":"issue.vote.downvotes_count",{count})}
        {#if readOnly}<span>{value===1 ? "↑":"↓"} {compact?count:label}</span>
        {:else if viewer}
          <button type="button" class="secondary" aria-pressed={votes.some(row=>row.actor===viewer!.id && row.vote===value)}
            aria-label={t(value===1 ? "issue.vote.click_to_upvote":"issue.vote.click_to_downvote")} disabled={busy}
            onclick={()=>vote(viewer!.id,value)}>{value===1 ? "↑":"↓"} {compact?count:label}</button>
        {:else}<a href={next} aria-label={t(value===1 ? "issue.vote.click_to_upvote":"issue.vote.click_to_downvote")}>{value===1 ? "↑":"↓"} {compact?count:label}</a>{/if}
      {/each}
    </section>
  {/if}
  {#if settings.is_reactions_enabled}
    <section aria-label={t("common.actions.add_reaction")}>
      <h3>{t("common.actions.add_reaction")}</h3>
      {#each codes as code (code)}
        {@const entries=reactions.filter(row=>reactionIdentity(row.reaction)===reactionIdentity(code))}
        {@const count=new Set(entries.map(row=>row.actor)).size}
        {#if readOnly}<span>{reactionEmoji(code)} {count}</span>
        {:else if viewer}
          <button type="button" class="secondary" aria-pressed={entries.some(row=>row.actor===viewer!.id)}
            disabled={busy} onclick={()=>react(viewer!.id,code)}>{reactionEmoji(code)} {count}</button>
        {:else}<a href={next}>{reactionEmoji(code)} {count}</a>{/if}
      {/each}
      {#if viewer && !readOnly}
        <ReactionPicker onSelect={code=>react(viewer!.id,code)} disabled={busy}/>
      {:else if !readOnly}<a href={next} aria-label={t("common.actions.add_reaction")}>☺<sup>+</sup></a>{/if}
    </section>
  {/if}
  {#if settings.is_comments_enabled && !compact}
    <Comments path={path+"comments/"} guard="space" mayPost={Boolean(viewer)} publicAnchor={anchor} {readOnly} viewerId={viewer?.id}
      reactionPath={settings.is_reactions_enabled ? id=>commentRoot+encodeURIComponent(id)+"/reactions/" : undefined} signInUrl={next} />
  {/if}
  {#if !viewer && !compact && !readOnly}<a href={next}>{t("auth.common.login")}</a>{/if}
</div>
{#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}

<style>
  .compact,.compact section{display:flex;gap:.25rem;align-items:center;flex-wrap:wrap}.compact h3{display:none}
  .compact{padding:0 .55rem .45rem}.compact section{margin:0}.compact a,.compact button{padding:.1rem .35rem;font-size:.75rem;text-decoration:none}
</style>
