/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
export type Person = { id: string; display_name: string };
export type WikiSummary = {
  id: string;
  title: string;
  parent_id: string | null;
  position: number;
  tags: string[];
  visibility: "private" | "project";
  version: number;
  updated_at: string;
  updated_by: Person | null;
  may_edit: boolean;
  may_change_visibility: boolean;
  deleted_at: string | null;
  recoverable_until?: string;
  may_restore?: boolean;
  starred: boolean;
  watching: boolean;
};
export type WikiHome = { pages: WikiSummary[]; recent: WikiSummary[]; tags: string[]; may_write: boolean };
export type WikiAsset = {
  id: string;
  name: string;
  size: number;
  mime_type: string;
  url: string;
  download_url: string;
};
export type WikiLink = { id: string; title: string; url: string; type?: string };
export type WikiRendered = {
  html: string;
  headings: Array<{ id: string; text: string; level: number }>;
  links: WikiLink[];
};
export type WikiPage = WikiSummary &
  WikiRendered & { body: string; may_copy_document: boolean; attachments: WikiAsset[] };
export type WikiVersion = {
  version: number;
  title: string;
  body: string;
  parent_id: string | null;
  position: number;
  tags: string[];
  visibility: string;
  created_at: string;
  created_by: Person | null;
};
export type WikiDraft = {
  title: string;
  body: string;
  parent_id: string | null;
  position: number;
  tags: string[];
  visibility: "private" | "project";
  base_version: number;
};
export type Delta = { kind: "same" | "add" | "remove"; text: string };

export function wikiTree(pages: WikiSummary[]) {
  const parents = new Map<string, WikiSummary[]>(),
    known = new Set(pages.map((page) => page.id));
  for (const page of pages) {
    const key = page.parent_id && known.has(page.parent_id) ? page.parent_id : "";
    const siblings = parents.get(key);
    if (siblings) siblings.push(page);
    else parents.set(key, [page]);
  }
  const result: Array<{ page: WikiSummary; depth: number }> = [],
    seen = new Set<string>();
  const stack = (parents.get("") ?? [])
    .toSorted((a, b) => b.position - a.position || b.title.localeCompare(a.title))
    .map((page) => ({ page, depth: 0 }));
  while (stack.length) {
    const node = stack.pop()!;
    if (seen.has(node.page.id)) continue;
    seen.add(node.page.id);
    result.push(node);
    for (const child of (parents.get(node.page.id) ?? []).toSorted(
      (a, b) => b.position - a.position || b.title.localeCompare(a.title)
    ))
      stack.push({ page: child, depth: node.depth + 1 });
  }
  return result;
}

/** Compare Markdown lines. Limit the LCS matrix for very large replacements. */
export function wikiDiff(before: string, after: string): Delta[] {
  const left = before.split("\n"),
    right = after.split("\n");
  let start = 0,
    end = 0;
  while (start < left.length && start < right.length && left[start] === right[start]) start++;
  while (
    end < left.length - start &&
    end < right.length - start &&
    left[left.length - end - 1] === right[right.length - end - 1]
  )
    end++;
  const a = left.slice(start, left.length - end),
    b = right.slice(start, right.length - end),
    out: Delta[] = left.slice(0, start).map((text) => ({ kind: "same", text }));
  if (a.length * b.length > 250000) {
    for (const text of a) out.push({ kind: "remove", text });
    for (const text of b) out.push({ kind: "add", text });
  } else {
    const width = b.length + 1,
      cell = new Uint32Array((a.length + 1) * width);
    for (let i = a.length - 1; i >= 0; i--)
      for (let j = b.length - 1; j >= 0; j--)
        cell[i * width + j] =
          a[i] === b[j]
            ? 1 + cell[(i + 1) * width + j + 1]
            : Math.max(cell[(i + 1) * width + j], cell[i * width + j + 1]);
    for (let i = 0, j = 0; i < a.length || j < b.length; ) {
      if (i < a.length && j < b.length && a[i] === b[j]) {
        out.push({ kind: "same", text: a[i++] });
        j++;
      } else if (i < a.length && (j === b.length || cell[(i + 1) * width + j] >= cell[i * width + j + 1]))
        out.push({ kind: "remove", text: a[i++] });
      else out.push({ kind: "add", text: b[j++] });
    }
  }
  return out.concat(left.slice(left.length - end).map((text) => ({ kind: "same", text })));
}
export function wikiDraft(page?: WikiPage): WikiDraft {
  return {
    title: page?.title ?? "",
    body: page?.body ?? "",
    tags: [...(page?.tags ?? [])],
    parent_id: page?.parent_id ?? null,
    position: page?.position ?? 0,
    visibility: page?.visibility ?? "project",
    base_version: page?.version ?? 0,
  };
}
export function markdownLink(title: string, url: string, image = false) {
  const name = title.replaceAll("\\", "\\\\").replaceAll("[", "\\[").replaceAll("]", "\\]");
  return (image ? "!" : "") + "[" + name + "](" + url.replaceAll("(", "%28").replaceAll(")", "%29") + ")";
}
