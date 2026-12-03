/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import type { WorkItem } from "../issues/presentation";

export type Scale = "day" | "week" | "month";
export const dayNumber = (date: string) => Date.parse(date.slice(0, 10) + "T00:00:00Z") / 86400000;
export const isoDay = (value: number) => new Date(value * 86400000).toISOString().slice(0, 10);

export function rangeFor(anchor: number, scale: Scale) {
  if (scale === "month") {
    const time = new Date(anchor * 86400000);
    const month = (offset: number) => Date.UTC(time.getUTCFullYear(), time.getUTCMonth() + offset, 1) / 86400000;
    return { start: month(0), end: month(6) - 1 };
  }
  const start = scale === "week" ? anchor - ((new Date(anchor * 86400000).getUTCDay() + 6) % 7) : anchor;
  return { start, end: start + (scale === "week" ? 55 : 13) };
}

export function hierarchy(items: WorkItem[], collapsed: string[]) {
  const byId = new Map(items.map(item => [item.id, item]));
  const children = new Map<string, WorkItem[]>();
  for (const item of items) {
    const parent = item.parent_id && byId.has(item.parent_id) ? item.parent_id : "";
    const siblings = children.get(parent) || [];
    siblings.push(item);
    children.set(parent, siblings);
  }
  const result: { item: WorkItem; depth: number; hasChildren: boolean }[] = [];
  const seen = new Set<string>();
  function visit(root: WorkItem) {
    const stack = [{ item: root, depth: 0, visible: true }];
    while (stack.length) {
      const { item, depth, visible } = stack.pop()!;
      if (seen.has(item.id)) continue;
      seen.add(item.id);
      const nested = children.get(item.id) || [];
      if (visible) result.push({ item, depth, hasChildren: nested.length > 0 });
      for (let index = nested.length - 1; index >= 0; index--) {
        stack.push({ item: nested[index], depth: depth + 1, visible: visible && !collapsed.includes(item.id) });
      }
    }
  }
  for (const item of children.get("") || []) visit(item);
  // Older imported records may contain parent cycles. Render their first occurrence exactly once.
  for (const item of items) if (!seen.has(item.id)) visit(item);
  return result;
}
