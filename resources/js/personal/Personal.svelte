<script lang="ts">
  import { t, type Boot } from "../surface";
  import Icon from "../navigation/Icon.svelte";
  import Dashboard from "./Dashboard.svelte";
  import Notes from "./Notes.svelte";
  import Inbox from "./Inbox.svelte";
  import Insights from "./Insights.svelte";
  import left from "./art/cta-l-1-light.webp?url";
  import upper from "./art/cta-r-1-light.webp?url";
  import lower from "./art/cta-r-2-light.webp?url";
  import leftDark from "./art/cta-l-1-dark.webp?url";
  import upperDark from "./art/cta-r-1-dark.webp?url";
  import lowerDark from "./art/cta-r-2-dark.webp?url";
  import "./personal.css";
  let { boot }: { boot: Boot } = $props();
  const features = [
    "10000_feet_view",
    "get_snapshot_of_each_active_cycle",
    "compare_burndowns",
    "quickly_see_make_or_break_issues",
    "zoom_into_cycles_that_need_attention",
    "stay_ahead_of_blockers",
  ];
</script>

<div class="personal">
  {#if boot.workspaceSlug && boot.user}
    {#if boot.screen === "dashboard"}{#if boot.backtask}{#await import("../backtask/AnnouncementList.svelte") then {default:Announcements}}<Announcements slug={boot.workspaceSlug}/>{/await}{#await import("../backtask/TeamDashboard.svelte") then {default:TeamDashboard}}<TeamDashboard slug={boot.workspaceSlug} actor={boot.user.id}/>{/await}{:else}<Dashboard
        slug={boot.workspaceSlug}
        user={boot.user}
        role={boot.workspaceRole ?? 5}
        locale={boot.locale || "ja"}
      />{/if}
    {:else if boot.screen === "stickies" || boot.screen === "drafts"}<Notes
        slug={boot.workspaceSlug}
        kind={boot.screen}
        role={boot.workspaceRole ?? 5}
      />
    {:else if boot.screen === "notifications"}<Inbox
        slug={boot.workspaceSlug}
      />
    {:else if boot.screen === "active-cycles"}<header class="personal-bar">
        <h1><Icon name="Cycles" />{t("active_cycles")}</h1>
        <small class="pro-badge"
          >{boot.locale?.startsWith("ja") ? "プロ" : "Pro"}</small
        >
      </header>
      <div class="upgrade-content">
        <section class="cycle-hero">
          <img class="hero-left art-dark" src={leftDark} alt="" /><img
            class="hero-upper art-dark"
            src={upperDark}
            alt=""
          /><img class="hero-lower art-dark" src={lowerDark} alt="" /><img
            class="hero-left art-light"
            src={left}
            alt=""
          />
          <div>
            <h2>{t("on_demand_snapshots_of_all_your_cycles")}</h2>
            <p>{t("active_cycles_description")}</p>
            <a
              href="https://plane.so/pricing"
              class="primary"
              target="_blank"
              rel="noreferrer">{t("upgrade")}</a
            >
          </div>
          <img class="hero-upper art-light" src={upper} alt="" /><img
            class="hero-lower art-light"
            src={lower}
            alt=""
          />
        </section>
        <div class="features-grid">
          {#each features as key, index}<section>
              <h3>
                {t(key)}<Icon
                  name={[
                    "Projects",
                    "Cycles",
                    "Analytics",
                    "Intake",
                    "Search",
                    "Analytics",
                  ][index]}
                />
              </h3>
              <p>{t(key + "_description")}</p>
            </section>{/each}
        </div>
      </div>
    {:else}<Insights {boot} />{/if}{/if}
</div>
