/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import { apiRequest } from "../auth/client.ts";
import { uuidPattern } from "./schema.ts";
import type { Node } from "@tiptap/pm/model";
type Person = { member: { id: string; display_name: string } };
export function pageEntities(slug: string, project: string, label: (key: string) => string) {
  const workspace = "/api/workspaces/" + encodeURIComponent(slug) + "/";
  const lookups = new Map<string, Promise<{ name: string; url?: string } | undefined>>();
  let people: Promise<Person[]> | undefined;
  function identify(type: string, id: string, pid: string) {
    const key = [type, id, pid].join(":");
    let lookup = lookups.get(key);
    if (!lookup) {
      lookup = (async () => {
        if (!uuidPattern.test(id) || !uuidPattern.test(pid)) return;
        const prefix = "/" + encodeURIComponent(slug) + "/projects/" + pid + "/",
          api = workspace + "projects/" + pid + "/";
        if (type === "user_mention") {
          people ??= apiRequest("web", workspace + "members/");
          const person = (await people!)?.find((row) => row.member.id === id)?.member;
          return person
            ? { name: "@" + person.display_name, url: "/" + encodeURIComponent(slug) + "/profile/" + id + "/" }
            : undefined;
        }
        if (type === "project") {
          const item = await apiRequest("web", workspace + "projects/" + id + "/");
          return { name: item.name, url: "/" + encodeURIComponent(slug) + "/projects/" + id + "/issues/" };
        }
        const segments: Record<string, string> = { issue: "issues", cycle: "cycles", module: "modules", page: "pages" };
        if (!Object.hasOwn(segments, type)) return;
        const item = await apiRequest("web", api + segments[type] + "/" + id + "/");
        return {
          name: item.name,
          url: type === "issue" ? prefix + "issues/?issue=" + id : prefix + segments[type] + "/" + id + "/",
        };
      })().catch(() => undefined);
      lookups.set(key, lookup);
    }
    return lookup;
  }
  async function decorate(el: HTMLElement) {
    const { entity: type = "user_mention", id = "", project: pid = project } = el.dataset;
    el.contentEditable = "false";
    el.textContent =
      type === "user_mention"
        ? "@" + label("members")
        : label(
            { issue: "common.work_item", project: "projects", page: "pages", cycle: "cycles", module: "modules" }[
              type
            ] ?? "common.work_item"
          );
    const row=await identify(type,id,pid);
      if (!row) return;
      const a = document.createElement("a");
      a.href = row.url ?? "#";
      a.textContent = row.name;
      el.replaceChildren(a);
  }
  function nodeView(node: Node) {
    const block = node.type.name === "issue-embed-component",
      el = document.createElement(block ? "div" : "span");
    el.dataset.entity = node.attrs.entity_name ?? (block ? "issue" : "user_mention");
    el.dataset.id = node.attrs.entity_identifier ?? "";
    if (node.attrs.project_identifier) el.dataset.project = node.attrs.project_identifier;
    if (block) el.dataset.embed = "";
    decorate(el);
    return { dom: el };
  }
  return { decorate, nodeViews: { mention: nodeView, "issue-embed-component": nodeView } };
}
