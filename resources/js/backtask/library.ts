/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
export const sections = ["search", "recent", "favorites", "watching", "gantt"] as const;
export type LibrarySection = (typeof sections)[number];
export type LibraryKind = "project" | "issue" | "wiki" | "page" | "file";
export type LibraryItem = {
  id: string;
  kind: LibraryKind;
  title: string;
  source?: "issue" | "wiki" | "shared" | "document";
  url: string;
  snippet: string;
  preview_url?: string | null;
  download_url?: string;
  project_id: string;
  project_name: string;
  identifier: string;
  number: number | null;
  start_date: string | null;
  target_date: string | null;
  activity_at: string;
  last_change: string | null;
  note: string | null;
  favorite_id: string | null;
  watching: boolean;
};
export type Library = {
  may_star: boolean;
  total: number;
  page: number;
  pages: number;
  results: LibraryItem[];
  projects: { id: string; name: string }[];
  workspaces: { slug: string; name: string }[];
};

function fold(text: string) {
  return text
    .normalize("NFKC")
    .toLowerCase()
    .replace(/[ァ-ヶ]/gu, (c) => String.fromCharCode(c.charCodeAt(0) - 96));
}
export function highlights(text: string, term: string): { text: string; match: boolean }[] {
  const query = fold(term.trim());
  if (!query) return [{ text, match: false }];
  let normalized = "",
    offsets: number[] = [];
  for (const { segment, index } of new Intl.Segmenter(undefined, { granularity: "grapheme" }).segment(text)) {
    const value = fold(segment);
    normalized += value;
    for (let n = 0; n < value.length; n++) offsets.push(index);
  }
  offsets.push(text.length);
  const parts: { text: string; match: boolean }[] = [];
  let last = 0,
    i = 0;
  while (i < normalized.length) {
    const match = normalized.indexOf(query, i);
    if (match < 0) break;
    i = match + query.length;
    while (i < offsets.length - 1 && offsets[i] === offsets[i - 1]) i++;
    const start = offsets[match],
      end = offsets[i];
    if (start > last) parts.push({ text: text.slice(last, start), match: false });
    parts.push({ text: text.slice(start, end), match: true });
    last = end;
  }
  if (last < text.length) parts.push({ text: text.slice(last), match: false });
  return parts;
}
export function ganttBounds(items: LibraryItem[]) {
  const day = (date: string) => Math.floor(Date.parse(date.slice(0, 10) + "T00:00:00Z") / 86400000);
  const bars = items
    .filter((row) => row.start_date || row.target_date)
    .map((row) => {
      const start = day(row.start_date ?? row.target_date!),
        end = day(row.target_date ?? row.start_date!);
      return { row, start: Math.min(start, end), end: Math.max(start, end) };
    });
  const from = Math.min(...bars.map((b) => b.start)),
    to = Math.max(...bars.map((b) => b.end));
  return { bars, from, to, span: Math.max(1, to - from + 1) };
}
