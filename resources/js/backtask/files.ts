/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
export type Named = { id: string; name: string };
export type SharedFile = Named & { kind: "file" | "folder"; mime_type: string; size: number; updated_at: string;
  preview: boolean; issue: Named | null; page: Named | null };
export type Folder = Named & { parent_id: string };
export type Directory = { items: SharedFile[]; folders: Folder[]; breadcrumbs: Named[]; used_bytes: number };
export const directoryRoot = "00000000-0000-0000-0000-000000000000";
export const label = (ja: string, en: string) => document.documentElement.lang.startsWith("ja") ? ja : en;

export function folderPath(folder: Folder, folders: Folder[]) {
  const path = [folder.name];
  let id = folder.parent_id;
  const index = new Map(folders.map(row => [row.id,row]));
  const seen = new Set([folder.id]);
  while (index.has(id) && !seen.has(id)) {
    const parent = index.get(id)!;
    path.unshift(parent.name);
    seen.add(id);
    id = parent.parent_id;
  }
  return path.join(" / ");
}
export function byteSize(value: number) {
  if (value < 1024) return value + " B";
  if (value < 1024 ** 2) return (value / 1024).toFixed(1) + " KiB";
  return (value / (1024 ** 2)).toFixed(1) + " MiB";
}
