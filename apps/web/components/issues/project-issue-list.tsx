/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { useEffect, useLayoutEffect, useRef } from "react";
import { observer } from "mobx-react";
import { Link, useLocation, useNavigate, useSearchParams } from "react-router";
import useSWR from "swr";
import { validate as isUuid } from "uuid";
import { Button } from "@makeplane/propel/components/button";
import { Input } from "@makeplane/propel/components/input";
import { useTranslation } from "@plane/i18n";
import { EIssuesStoreType } from "@plane/types";
import type { IProject } from "@plane/types";
import { projectIssueListFilters, projectIssueListLocation } from "@/helpers/project-issue-list-location";
import { useCommandPalette } from "@/hooks/store/use-command-palette";
import { useIssueDetail } from "@/hooks/store/use-issue-detail";
import { useMember } from "@/hooks/store/use-member";
import { useProjectState } from "@/hooks/store/use-project-state";
import { useUser } from "@/hooks/store/user";
import { IssueService } from "@/services/issue/issue.service";
import { IssuePeekOverview } from "./peek-overview";

const service = new IssueService();

export const ProjectIssueList = observer(function ProjectIssueList({
  workspaceSlug,
  project,
}: {
  workspaceSlug: string;
  project: IProject;
}) {
  const { t, currentLocale } = useTranslation();
  const { data: user } = useUser();
  const { getProjectStates } = useProjectState();
  const {
    getUserDetails,
    project: { getProjectMemberIds },
  } = useMember();
  const { setPeekIssue } = useIssueDetail();
  const { isCreateIssueModalOpen } = useCommandPalette();
  const [params, setParams] = useSearchParams();
  const location = useLocation();
  const navigate = useNavigate();
  const search = params.get("q") ?? "";
  const state = params.get("state") ?? "";
  const assignee = params.get("assignee") ?? "";
  const cursor = params.get("cursor") ?? "";
  const selected = params.get("issue");
  const issueId = selected && isUuid(selected) ? selected : null;
  const states = getProjectStates(project.id) ?? [];
  const members = getProjectMemberIds(project.id, false) ?? [];
  const searchInput = useRef<HTMLInputElement>(null);
  const lastOpened = useRef<string | null>(null);
  const wasCreating = useRef(false);
  const scrollArea = useRef<HTMLDivElement>(null);
  const { data, error, mutate } = useSWR(
    user ? ["project-issue-list", user.id, workspaceSlug, project.id, search, state, assignee, cursor] : null,
    () =>
      service.getIssues(workspaceSlug, project.id, {
        issue_search: search,
        state,
        assignees: assignee,
        cursor: cursor || undefined,
        per_page: "50",
      })
  );

  useLayoutEffect(() => {
    if (!issueId) return;
    lastOpened.current = issueId;
    setPeekIssue({ workspaceSlug, projectId: project.id, issueId });
    return () => setPeekIssue(undefined);
  }, [workspaceSlug, project.id, issueId, setPeekIssue]);

  useLayoutEffect(() => {
    if (scrollArea.current) scrollArea.current.scrollTop = 0;
  }, [search, state, assignee, cursor]);

  useEffect(() => {
    if (!issueId && lastOpened.current) {
      const row = document.getElementById(`issue-${lastOpened.current}`);
      (row ?? searchInput.current)?.focus({ preventScroll: true });
      lastOpened.current = null;
      void mutate();
    }
    if (wasCreating.current && !isCreateIssueModalOpen) void mutate();
    wasCreating.current = isCreateIssueModalOpen;
  }, [issueId, isCreateIssueModalOpen, mutate]);

  const applyFilters = (form: HTMLFormElement) => {
    setParams(projectIssueListFilters(params, new FormData(form)), { preventScrollReset: true });
  };

  const changePage = (cursor: string) => {
    setParams(projectIssueListLocation(params, "cursor", cursor), { preventScrollReset: true });
  };

  const closePanel = () => {
    if (location.state?.fromProjectList) void navigate(-1);
    else {
      const next = projectIssueListLocation(params, "issue", "");
      setParams(next, { replace: true, preventScrollReset: true });
    }
  };

  const items = data && Array.isArray(data.results) ? data.results : [];
  const columns = "lg:grid-cols-[minmax(0,3fr)_minmax(0,1fr)_minmax(0,1fr)_minmax(0,.6fr)_minmax(0,.9fr)]";
  return (
    <div className="relative flex size-full min-w-0 flex-col bg-surface-1">
      <div inert={!!issueId} className="flex min-h-0 flex-1 flex-col">
        <form
          className="flex flex-wrap items-end gap-3 border-b border-subtle p-4"
          onSubmit={(event) => {
            event.preventDefault();
            applyFilters(event.currentTarget);
          }}
        >
          <label className="flex min-w-0 basis-full flex-col gap-1 text-body-xs-medium sm:basis-64">
            {t("issue_list_preview.search")}
            <Input size="md" key={search} ref={searchInput} name="q" type="search" defaultValue={search} />
          </label>
          {[
            {
              key: "state" as const,
              label: t("state"),
              value: state,
              options: states.map((s) => ({ id: s.id, name: s.name })),
            },
            {
              key: "assignee" as const,
              label: t("assignee"),
              value: assignee,
              options: members.map((id) => ({ id, name: getUserDetails(id)?.display_name ?? id })),
            },
          ].map((filter) => (
            <label key={filter.key} className="flex min-w-0 flex-col gap-1 text-body-xs-medium">
              {filter.label}
              <select
                className="h-8 max-w-40 rounded-md border border-subtle bg-surface-1 px-2"
                name={filter.key}
                key={filter.value}
                defaultValue={filter.value}
                onChange={(event) => {
                  if (event.currentTarget.form) applyFilters(event.currentTarget.form);
                }}
              >
                <option value="">{t("common.all")}</option>
                {filter.options.map((option) => (
                  <option key={option.id} value={option.id}>
                    {option.name}
                  </option>
                ))}
              </select>
            </label>
          ))}
          <Button stretch="auto" type="submit" size="md" variant="secondary" label={t("search")} />
        </form>
        <div ref={scrollArea} className="min-h-0 flex-1 overflow-y-auto">
          <div
            aria-hidden="true"
            className={`sticky top-0 hidden gap-4 border-b border-subtle bg-layer-1 px-4 py-2 text-body-xs-medium text-secondary lg:grid ${columns}`}
          >
            {["title", "state", "assignee", "priority", "due_date"].map((key) => (
              <span key={key}>{t(key)}</span>
            ))}
          </div>
          {error ? (
            <div role="alert" className="flex items-center gap-3 p-4">
              {t("entity.fetch.failed", { entity: t("issue.label", { count: 2 }) })}
              <Button
                stretch="auto"
                variant="secondary"
                size="sm"
                onClick={() => void mutate()}
                label={t("common.retry")}
              />
            </div>
          ) : !data ? (
            <p role="status" className="p-4">
              {t("loading")}
            </p>
          ) : items.length === 0 ? (
            <p role="status" className="p-4">
              {t("common.search.no_results.title")}
            </p>
          ) : (
            <ul>
              {items.map((item) => {
                const next = projectIssueListLocation(params, "issue", item.id);
                const properties = [
                  ["state", states.find((s) => s.id === item.state_id)?.name ?? t("none")],
                  [
                    "assignee",
                    item.assignee_ids
                      .map((id) => getUserDetails(id)?.display_name)
                      .filter(Boolean)
                      .join(currentLocale === "ja" ? "、" : ", ") || t("unassigned"),
                  ],
                  [
                    "priority",
                    item.priority && item.priority !== "none" ? t(`issue.priority.${item.priority}`) : t("none"),
                  ],
                  ["due_date", item.target_date ?? t("none")],
                ];
                return (
                  <li
                    key={item.id}
                    className={`grid min-w-0 gap-2 border-b border-subtle px-4 py-3 lg:items-center lg:gap-4 ${columns}`}
                  >
                    <Link
                      id={`issue-${item.id}`}
                      to={{ search: next.toString() }}
                      state={{ fromProjectList: true }}
                      preventScrollReset
                      className="min-w-0 text-body-sm-medium break-words text-primary hover:underline"
                    >
                      <span className="mr-2 text-body-xs-regular text-tertiary">
                        {project.identifier}-{item.sequence_id}
                      </span>
                      {item.name}
                    </Link>
                    <div className="flex min-w-0 flex-wrap gap-x-4 gap-y-1 lg:contents">
                      {properties.map(([key, value]) => (
                        <span key={key} className="min-w-0 text-body-xs-regular break-words">
                          <span className="mr-1 text-tertiary lg:sr-only">{t(key)}</span>
                          {value}
                        </span>
                      ))}
                    </div>
                  </li>
                );
              })}
            </ul>
          )}
          {data && (data.prev_page_results || data.next_page_results) && (
            <div className="flex justify-center gap-3 p-4">
              <Button
                stretch="auto"
                variant="secondary"
                size="md"
                disabled={!data.prev_page_results}
                onClick={() => changePage(data.prev_cursor)}
                label={t("common.back")}
              />
              <Button
                stretch="auto"
                variant="secondary"
                size="md"
                disabled={!data.next_page_results}
                onClick={() => changePage(data.next_cursor)}
                label={t("next")}
              />
            </div>
          )}
        </div>
      </div>
      {issueId && <IssuePeekOverview key={issueId} storeType={EIssuesStoreType.PROJECT} onClosePanel={closePanel} />}
    </div>
  );
});
