import assert from "node:assert/strict";
import test from "node:test";
import { ganttBounds, highlights } from "../../resources/js/backtask/library.ts";

test("Japanese search highlights the source graphemes after normalizing kana and width", () => {
  assert.deepEqual(highlights("画面：ｶﾞｲﾄﾞ ガイド", "がいど"), [
    { text: "画面：", match: false },
    { text: "ｶﾞｲﾄﾞ", match: true },
    { text: " ", match: false },
    { text: "ガイド", match: true },
  ]);
});
test("Gantt spans actual calendar days and includes single-date milestones", () => {
  const d = ganttBounds([
    { start_date: "2026-12-01", target_date: "2026-12-03" },
    { target_date: "2026-12-04" },
    { start_date: null, target_date: null },
  ]);
  assert.equal(d.bars.length, 2);
  assert.equal(d.span, 4);
  assert.equal(d.bars[1].start, d.bars[1].end);
});
