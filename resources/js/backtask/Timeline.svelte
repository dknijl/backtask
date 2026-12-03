<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { issueDate, type WorkItem } from "../issues/presentation";
  import { label } from "./files";
  import { workingCount, type WorkingCalendar } from "./workdays";
  import { dayNumber, isoDay, hierarchy, rangeFor, type Scale } from "./timeline";

  let { items, identifier, href, base }: { items: WorkItem[]; identifier: string; href: (item: WorkItem) => string; base: string } = $props();
  const language = document.documentElement.lang || "ja";
  const now = new Date();
  const today = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate()) / 86400000;
  const working = $derived(apiRequest("web", base.split("/projects/")[0] + "/backtask-operations/policy/") as Promise<WorkingCalendar>);
  let scale = $state<Scale>("week"), anchor = $state<number | null>(null), collapsed = $state<string[]>([]);
  const days = $derived(items.flatMap(item => [item.start_date, item.target_date].filter((d): d is string => Boolean(d)).map(dayNumber)));
  const extent = $derived(days.length ? days.reduce((r,d)=>({start:Math.min(r.start,d),end:Math.max(r.end,d)}), {start:days[0],end:days[0]}) : rangeFor(today, scale));
  let limit = $state(100);
  const range = $derived(anchor === null ? extent : rangeFor(anchor, scale));
  const span = $derived(range.end - range.start + 1);
  const rows = $derived(hierarchy(items, collapsed));
  const ticks = $derived.by(() => {
    const result: number[] = [];
    // Use calendar month boundaries. Bound label density even for very long imported schedules.
    if (scale === "month") {
      const first = new Date(range.start * 86400000);
      const step = Math.max(1, Math.ceil(span / 30.4 / 10));
      for (let index = 0; ; index += step) {
        const tick = Date.UTC(first.getUTCFullYear(), first.getUTCMonth() + index, 1) / 86400000;
        if (tick > range.end) break;
        result.push(Math.max(tick, range.start));
      }
    } else {
      const unit = scale === "week" ? 7 : 1;
      const step = unit * Math.max(1, Math.ceil(span / unit / 10));
      for (let tick = range.start; tick <= range.end; tick += step) result.push(tick);
    }
    return result;
  });
  const position = (day: number) => 100 * (day - range.start) / span;
  const tickFormat = $derived(new Intl.DateTimeFormat(language, scale === "month" ? {year:"numeric",month:"short",timeZone:"UTC"} : {month:"numeric",day:"numeric",timeZone:"UTC"}));
  function step(direction: number) {
    const period = rangeFor(anchor ?? range.start, scale);
    anchor = direction > 0 ? period.end + 1 : scale === "month"
      ? Date.UTC(new Date(period.start * 86400000).getUTCFullYear(), new Date(period.start * 86400000).getUTCMonth() - 6, 1) / 86400000
      : period.start - (period.end - period.start + 1);
  }
</script>
<section class="bt-timeline" aria-label={label("ガントチャート","Gantt chart")}>
  <div class="tools">
    <label>{label("表示単位","Time scale")}
      <select bind:value={scale} onchange={()=>anchor=anchor??range.start}>
        <option value="day">{label("日","Day")}</option><option value="week">{label("週","Week")}</option><option value="month">{label("月","Month")}</option>
      </select>
    </label>
    <button aria-label={label("前の期間","Previous period")} onclick={()=>step(-1)}>‹</button>
    <button onclick={()=>anchor=today}>{label("今日","Today")}</button>
    <button aria-label={label("次の期間","Next period")} onclick={()=>step(1)}>›</button>
    <button onclick={()=>anchor=null}>{label("全期間","Full range")}</button>
    <span aria-live="polite">{issueDate(isoDay(range.start),language)} — {issueDate(isoDay(range.end),language)}</span>
  </div>
  <div class="grid">
    <div class="axis"><strong>{label("課題","Issue")}</strong><div>{#each ticks as point (point)}<time style:left={position(point)+"%"}>{tickFormat.format(new Date(point*86400000))}</time>{/each}</div></div>
    {#each rows.slice(0,limit) as {item, depth, hasChildren} (item.id)}
      {@const first=item.start_date||item.target_date}
      {@const last=item.target_date||item.start_date}
      <div class="issue-timeline-row">
        <div class="name" style:padding-inline-start={Math.min(4,depth)*12+6+"px"}>
          {#if hasChildren}<button aria-label={label("子課題","Sub-items")+" · "+item.name} aria-expanded={!collapsed.includes(item.id)} onclick={()=>collapsed=collapsed.includes(item.id)?collapsed.filter(id=>id!==item.id):[...collapsed,item.id]}>{collapsed.includes(item.id)?"▸":"▾"}</button>{/if}
          <div><a data-plane-nav href={href(item)}>{identifier}-{item.sequence_id} · {item.name}</a>
            <small>{issueDate(item.start_date,language)} — {issueDate(item.target_date,language)}{#if first && last}{#await working then calendar} · {workingCount(first,last,calendar)} {label("稼働日","working days")}{:catch} · {label("稼働日を取得できません","Working days unavailable")}{/await}{/if}</small></div>
        </div>
        <div class="issue-timeline-track">
          {#each ticks as point (point)}<i class="tick" style:left={position(point)+"%"}></i>{/each}
          {#if today>=range.start && today<=range.end}<i class="today" title={label("今日","Today")} style:left={position(today)+"%"}></i>{/if}
          {#if first && last && dayNumber(last)>=range.start && dayNumber(first)<=range.end}
            {@const begin=Math.max(dayNumber(first),range.start)}
            <a class:partial={!item.start_date || !item.target_date} class="bar" data-plane-nav href={href(item)} aria-label={item.name+" · "+issueDate(first,language)+" — "+issueDate(last,language)} style:left={position(begin)+"%"} style:width={100*(Math.min(dayNumber(last),range.end)-begin+1)/span+"%"}></a>
          {/if}
        </div>
      </div>
    {/each}
  </div>
  {#if rows.length>limit}<button onclick={()=>limit+=100}>{label("さらに表示","Show more")} ({limit}/{rows.length})</button>{/if}
</section>
<style>
  .bt-timeline{margin:12px 0;color:var(--text-primary,currentColor)}.tools,.tools label,.name{display:flex;align-items:center;gap:6px}.tools{flex-wrap:wrap;margin:0 0 12px;font-size:12px}.tools>span{margin-inline-start:auto}.tools button,.tools select,.name button{font:inherit;color:inherit;background:var(--surface-1,transparent);border:1px solid var(--border-subtle,#cbd5d0);border-radius:5px;padding:4px 8px}.tools button,.name button{cursor:pointer}.grid{border:1px solid var(--border-subtle,#d1dbd5);border-radius:6px;overflow:hidden}.axis,.issue-timeline-row{display:grid;grid-template-columns:minmax(140px,34%) minmax(0,1fr);gap:0;margin:0;padding:0;border:0;border-bottom:1px solid var(--border-subtle,#d1dbd5)}.axis{background:var(--surface-2,#f3f6f4);font-size:11px;min-height:29px}.axis strong{padding:6px}.axis>div,.issue-timeline-track{position:relative;overflow:hidden;border-inline-start:1px solid var(--border-subtle,#d1dbd5)}.axis time{position:absolute;top:6px;white-space:nowrap;padding-left:3px}.name{min-width:0;padding-block:7px;padding-inline-end:8px}.name>div{min-width:0}.name a{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.name small{display:block;font-size:10px}.issue-timeline-track{height:100%;background:transparent;border-radius:0}.tick,.today{position:absolute;inset-block:0;border-left:1px solid var(--border-subtle,#e1e8e3)}.today{border-color:#cf682f;z-index:1;pointer-events:none}.bar{position:absolute;top:33%;height:34%;min-width:4px;border-radius:3px;background:var(--bt-accent,#247e61)}.partial{border:1px dashed currentColor;box-sizing:border-box}.issue-timeline-row:last-child{border-bottom:0}@media(max-width:600px){.axis,.issue-timeline-row{grid-template-columns:43% minmax(0,1fr)}.tools>span{width:100%;margin:0}.axis time:nth-child(even){display:none}.name small{font-size:9px}}
</style>
