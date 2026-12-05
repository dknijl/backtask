<script lang="ts">
  import {t} from "../surface";
  import plans from "./billing-plans.json";
  const keys=["pro","business","enterprise"] as const;
  let yearly=$state(true),compare=$state(false);
</script>
<svelte:head><title>{t("workspace_settings.settings.billing_and_plans.title")} · Backtask</title></svelte:head>
<div class="settings-panel billing"><h1>{t("workspace_settings.settings.billing_and_plans.heading")}</h1><p>{t("workspace_settings.settings.billing_and_plans.description")}</p>
<div class="settings-row"><div><h2>Community</h2><p>Unlimited projects, issues, cycles, modules, pages, and storage</p></div></div>
<h2>All plans</h2>
<div class="directory-filters"><button aria-pressed={!yearly} onclick={()=>yearly=false}>Monthly</button><button aria-pressed={yearly} onclick={()=>yearly=true}>Yearly</button></div>
<div class="billing-plans">{#each keys as k}{@const plan=plans.planDetails[k]}<article><h2>{plan.name}</h2>{#if "monthlyPrice" in plan}<b>${yearly ? plan.yearlyPrice : plan.monthlyPrice}</b><small> a user per month</small>{:else}<small>Quote on request</small>{/if}
<a class="billing-action" target="_blank" rel="noopener noreferrer" href={k==="enterprise"?"https://plane.so/talk-to-sales":"https://app.plane.so/upgrade/"+k+"/self-hosted?plan="+(yearly?"year":"month")}>{k==="pro"?"Upgrade to Pro":t("common.upgrade_cta.talk_to_sales")}</a>
<ul>{#each plans.planHighlights[k] as item}<li>{item}</li>{/each}</ul></article>{/each}</div>
<button class="secondary" aria-expanded={compare} onclick={()=>compare=!compare}>Compare all features</button>
{#if compare}<div class="comparison"><table><thead><tr><th>Features</th>{#each keys as k}<th>{plans.planDetails[k].name}</th>{/each}</tr></thead><tbody>
{#each plans.planComparison.filter(group=>!("cloudOnly" in group && group.cloudOnly)) as group}<tr><th colspan={keys.length+1}>{group.title}</th></tr>{#each group.features as feature}<tr><th>{feature.title}</th>{#each keys as k}{@const values=("self-hosted" in feature && feature["self-hosted"]) || feature.cloud}<td>{values[k]===true?"✓":values[k]===false?"—":values[k]??"—"}</td>{/each}</tr>{/each}{/each}</tbody></table></div>{/if}</div>
<style>
  .billing-action{display:block;text-align:center;color:var(--button-fg);background:var(--button-bg);padding:4px 10px;border-radius:5px;margin-top:8px;text-decoration:none}.billing{max-width:1000px}.billing-plans{display:grid;grid-template-columns:repeat(auto-fit,minmax(125px,1fr));gap:8px;margin:16px 0}.billing-plans article{border:1px solid var(--border-subtle);border-radius:6px;padding:12px}.billing-plans li{margin-block:6px}.comparison{overflow:auto}.comparison table{border-collapse:collapse;margin:12px 0;width:100%}.comparison :is(th,td){text-align:left;border:1px solid var(--border-subtle);padding:8px}
</style>
