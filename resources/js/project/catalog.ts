/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

export type CatalogKind = "states" | "labels";
export const stateGroups = ["backlog", "unstarted", "started", "completed", "cancelled"] as const;
export interface CatalogEntry {
  id: string;
  name: string;
  color?: string | null;
  description?: string | null;
  group?: string;
  default?: boolean;
  parent?: string | null;
}

type CatalogFields = { name: string; color: string; description: string; group?: string; parent?: string | null };

/** Compare form values against their displayed baseline so unrelated legacy fields survive a rename. */
export function catalogChanges(fields: CatalogFields, row?: CatalogEntry): Record<string, unknown> {
  if (!row) return fields;
  return Object.fromEntries(
    Object.entries(fields).filter(
      ([key, value]) => value !== (row[key as keyof CatalogFields] ?? (key === "parent" ? null : ""))
    )
  );
}

export function parentLabels(labels: CatalogEntry[], editingId?: string): CatalogEntry[] {
  if (!editingId) return labels;
  const parents = new Map(labels.map((label) => [label.id, label.parent]));
  return labels.filter((label) => {
    let candidate: string | null | undefined = label.id;
    const visited = new Set([editingId]);
    while (candidate) {
      if (visited.has(candidate)) return false;
      visited.add(candidate);
      candidate = parents.get(candidate);
    }
    return true;
  });
}

export function labelsToRemove(labels: CatalogEntry[], id: string): CatalogEntry[] {
  const children = new Map<string, string[]>();
  for (const label of labels) {
    if (!label.parent) continue;
    const group = children.get(label.parent) ?? [];
    group.push(label.id);
    children.set(label.parent, group);
  }
  const affected = new Set([id]);
  for (const parent of affected) {
    for (const child of children.get(parent) ?? []) affected.add(child);
  }
  return labels.filter((label) => affected.has(label.id));
}

export function selectionChanged(previous: string[], current: string[]): boolean {
  return previous.length !== current.length || current.some((id) => !previous.includes(id));
}
