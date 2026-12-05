<script lang="ts">
  import { setUpdateSurface, t, type Boot } from "./surface";
  import Recovery from "./auth/Recovery.svelte";
  import Onboarding from "./auth/Onboarding.svelte";
  import AccountPassword from "./auth/AccountPassword.svelte";
  import MemberSignIn from "./auth/MemberSignIn.svelte";
  import ErrorPage from "./navigation/ErrorPage.svelte";
  import MemberShell from "./navigation/MemberShell.svelte";
  import Profile from "./auth/Profile.svelte";
  import Workspaces from "./workspace/Workspaces.svelte";
  import WorkspaceExports from "./workspace/WorkspaceExports.svelte";
  import WorkspaceLogo from "./workspace/WorkspaceLogo.svelte";
  import WorkspaceCreate from "./workspace/WorkspaceCreate.svelte";
  import Invitations from "./workspace/Invitations.svelte";
  import Invitation from "./workspace/Invitation.svelte";
  import Intake from "./project/Intake.svelte";
  import ProjectPreferences from "./project/ProjectPreferences.svelte";
  import Webhooks from "./workspace/Webhooks.svelte";
  import Billing from "./workspace/Billing.svelte";
  import ArchivedProject from "./backtask/ArchivedProject.svelte";
  import BacktaskHome from "./backtask/ProjectHome.svelte";
  import Members from "./workspace/Members.svelte";
  import Groups from "./planning/Groups.svelte";
  import ProjectCatalog from "./project/ProjectCatalog.svelte";
  import Issues from "./issues/Issues.svelte";
  import Projects from "./workspace/Projects.svelte";
  import SavedViews from "./views/SavedViews.svelte";
  import Personal from "./personal/Personal.svelte";
  import PersonalTokens from "./auth/PersonalTokens.svelte";
  import ArchivedIssues from "./issues/ArchivedIssues.svelte";

  let { boot }: { boot: Boot } = $props();
  setUpdateSurface(changes => { boot = { ...boot, ...changes }; });
</script>
  {#if ["web-not-found","web-forbidden","web-error","web-maintenance"].includes(boot.screen)}
    <ErrorPage screen={boot.screen} reference={boot.errorReference}/>
  {:else if boot.screen === "forgot-password" || boot.screen === "reset-password"}
    <Recovery guard="web" reset={boot.screen === "reset-password"} home="/" />
  {:else if boot.screen === "onboarding" && boot.user}
    <Onboarding user={boot.user}/>
  {:else if boot.screen === "set-password" && boot.user}
    <AccountPassword standalone email={boot.user.email}/>
  {:else if boot.screen === "invitations" && boot.user}
    <Invitations email={boot.user.email}/>
  {:else if ["workspace-invitation","project-invitation"].includes(boot.screen)}
    <Invitation user={boot.user} kind={boot.screen === "project-invitation" ? "project" : "workspace"}/>
  {:else if boot.screen === "create-workspace" && boot.user}
    <WorkspaceCreate email={boot.user.email}/>
  {:else if boot.user}
    <MemberShell {boot}>
    {#if boot.screen === "user-profile" && boot.section === "departed"}
      <section class="settings-content"><h1>退会したメンバー</h1><p>このメンバーは現在、ワークスペースに参加していません。</p></section>
    {:else if ["dashboard", "stickies", "drafts", "notifications", "active-cycles", "analytics", "user-profile"].includes(boot.screen)}
      <Personal {boot} />
    {:else if boot.screen === "api-tokens"}
      <PersonalTokens />
    {:else if boot.screen === "workspaces"}
      <Workspaces />
    {:else if boot.screen==="backtask-archived-project" && boot.archive && boot.workspaceSlug}<ArchivedProject archive={boot.archive} slug={boot.workspaceSlug}/>
    {:else if boot.screen==="backtask-home" && boot.workspaceSlug && boot.projectId}<BacktaskHome {boot}/>
    {:else if boot.screen==="backtask-files" && boot.workspaceSlug && boot.projectId}
      {#await import("./backtask/Files.svelte") then {default:Files}}
        <Files slug={boot.workspaceSlug} project={boot.projectId} mayWrite={boot.mayWrite??false}/>
      {/await}
    {:else if boot.screen==="backtask-integrations" && boot.workspaceSlug && boot.projectId}
      {#await import("./backtask/Integrations.svelte") then {default:Integrations}}<Integrations slug={boot.workspaceSlug} project={boot.projectId}/>{/await}
    {:else if boot.screen==="backtask-operations" && boot.workspaceSlug}
      {#await import("./backtask/Operations.svelte") then {default:Operations}}<Operations slug={boot.workspaceSlug}/>{/await}
    {:else if boot.screen==="backtask-calendar" && boot.workspaceSlug}
      {#await import("./backtask/Calendar.svelte") then {default:Calendar}}<Calendar slug={boot.workspaceSlug}/>{/await}
    {:else if boot.screen==="backtask-library" && boot.workspaceSlug}
      {#await import("./backtask/WorkspaceLibrary.svelte") then {default:Library}}<Library slug={boot.workspaceSlug} section={boot.section as import("./backtask/library").LibrarySection}/>{/await}
    {:else if boot.screen==="backtask-teams" && boot.workspaceSlug}
      {#await import("./backtask/Teams.svelte") then {default:Teams}}
        <Teams slug={boot.workspaceSlug} mayWrite={boot.mayWrite??false}/>
      {/await}
    {:else if boot.screen==="backtask-attributes" && boot.workspaceSlug && boot.projectId}
      {#await import("./backtask/ProjectAttributes.svelte") then {default:Attributes}}
        <Attributes slug={boot.workspaceSlug} project={boot.projectId}/>
      {/await}
    {:else if boot.screen==="backtask-wiki" && boot.workspaceSlug && boot.projectId}
      {#await import("./backtask/Wiki.svelte") then {default:Wiki}}
        <Wiki slug={boot.workspaceSlug} project={boot.projectId} wikiId={boot.wikiId} mayImport={boot.projectRole===20} mayWrite={boot.mayWrite??false} actor={boot.user.id}/>
      {/await}
    {:else if (boot.screen === "pages" || boot.screen === "page") && boot.workspaceSlug && boot.projectId}
      {#await import("./pages/Pages.svelte")}
        <p role="status">{t("loading")}</p>
      {:then {default:Pages}}
        <Pages compatibility={boot.backtask??false} slug={boot.workspaceSlug} project={boot.projectId} pageId={boot.pageId} actor={boot.user.id} mayWrite={boot.mayWrite ?? false} socketPath={boot.socketPath ?? "/live/collaboration/"} />
      {/await}
    {:else if (boot.screen === "cycles" || boot.screen === "modules") && boot.workspaceSlug && boot.projectId && boot.projectIdentifier}
      <Groups kind={boot.screen} slug={boot.workspaceSlug} project={boot.projectId} identifier={boot.projectIdentifier} groupId={boot.groupId} mayWrite={boot.mayWrite ?? false} />
    {:else if boot.screen === "intake"}
      <Intake {boot}/>
    {:else if boot.screen === "group-archives" && (boot.section === "cycles" || boot.section === "modules") && boot.workspaceSlug && boot.projectId}
      <Groups kind={boot.section} archived slug={boot.workspaceSlug} project={boot.projectId} identifier={boot.projectIdentifier ?? ""} mayWrite={boot.mayWrite ?? false}/>
    {:else if ["project-settings","project-feature","estimates","automations"].includes(boot.screen)}
      <ProjectPreferences {boot}/>
    {:else if (boot.screen === "states" || boot.screen === "labels") && boot.workspaceSlug && boot.projectId && boot.projectIdentifier}
      <ProjectCatalog slug={boot.workspaceSlug} project={boot.projectId} identifier={boot.projectIdentifier} kind={boot.screen} mayWrite={boot.mayWrite ?? false} backtask={boot.backtask} />
    {:else if (boot.screen === "issues" || boot.screen === "work-item") && boot.workspaceSlug && boot.projectId && boot.projectIdentifier}
      <Issues compatibility={boot.backtask??false} fixedLayout={boot.backtaskLayout} savedDisplay={boot.issueDisplay} projectName={boot.projectName ?? boot.projectIdentifier} panelEnabled={!boot.backtask && (boot.issueListPanelEnabled ?? false)} selectedIssueId={boot.selectedIssueId} selectedMayWrite={boot.selectedMayWrite ?? false} selectedMayDelete={boot.selectedMayDelete ?? false} slug={boot.workspaceSlug} project={boot.projectId} identifier={boot.projectIdentifier} issueId={boot.issueId} mayWrite={boot.mayWrite ?? false} mayArchive={boot.mayArchive ?? false} mayDelete={boot.mayDelete ?? false} />
    {:else if boot.screen === "archived-issues" && boot.workspaceSlug && boot.projectId}
      <ArchivedIssues projectName={boot.projectName ?? boot.projectIdentifier ?? ""} identifier={boot.projectIdentifier ?? ""} slug={boot.workspaceSlug} project={boot.projectId} issueId={boot.issueId} />
    {:else if boot.screen === "saved-views" && boot.workspaceSlug}
      <SavedViews builtin={boot.section} slug={boot.workspaceSlug} project={boot.projectId} viewId={boot.viewId} actor={boot.user.id} role={boot.workspaceRole ?? 0} />
    {:else if boot.screen === "webhooks" && boot.workspaceSlug}
      <Webhooks slug={boot.workspaceSlug} id={boot.section}/>
    {:else if boot.screen === "billing"}
      <Billing/>
    {:else if boot.screen === "workspace-exports" && boot.workspaceSlug}
      <WorkspaceExports slug={boot.workspaceSlug} role={boot.workspaceRole ?? 0} />
    {:else if boot.screen === "workspace-settings" && boot.workspaceSlug}
      <WorkspaceLogo slug={boot.workspaceSlug} role={boot.workspaceRole ?? 0} />
    {:else if ["projects","project-archives","settings-projects"].includes(boot.screen) && boot.workspaceSlug}
      <Projects mayCreate={boot.mayCreateProject} compatibility={boot.backtask??false} slug={boot.workspaceSlug} role={boot.workspaceRole ?? 0} archived={boot.screen === "project-archives"} settings={boot.screen === "settings-projects"}/>
    {:else if boot.screen === "project-members" && boot.workspaceSlug && boot.projectId}
      <Members slug={boot.workspaceSlug} project={boot.projectId} actor={boot.user.id} actorRole={boot.workspaceRole ?? 0} canManage={boot.mayWrite}/>
    {:else if boot.screen === "members" && boot.workspaceSlug}
      <Members slug={boot.workspaceSlug} actor={boot.user.id} actorRole={boot.workspaceRole ?? 0} />
    {:else}
      <Profile user={boot.user} guard="web" />
    {/if}
    </MemberShell>
  {:else}
    <MemberSignIn guard="web" />
  {/if}
