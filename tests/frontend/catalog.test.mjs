import assert from "node:assert/strict";
import test from "node:test";
import { catalogChanges, parentLabels, labelsToRemove, selectionChanged } from "../../resources/js/project/catalog.ts";

test("a label cannot be moved under itself, its descendants or a corrupt cycle", () => {
  const labels = [
    { id: "top", parent: null },
    { id: "child", parent: "top" },
    { id: "grandchild", parent: "child" },
    { id: "independent", parent: null },
    { id: "loop", parent: "bad" },
    { id: "bad", parent: "loop" },
  ];
  assert.deepEqual(
    parentLabels(labels, "top").map((row) => row.id),
    ["independent"]
  );
  assert.deepEqual(
    labelsToRemove(labels, "top").map((row) => row.id),
    ["top", "child", "grandchild"]
  );
});

test("unchanged work-item labels are omitted on unrelated edits and an explicit removal is saved", () => {
  assert.equal(selectionChanged(["a", "b"], ["b", "a"]), false);
  assert.equal(selectionChanged(["a"], []), true);
  assert.equal(selectionChanged([], []), false);
  assert.equal(selectionChanged(["a"], ["b"]), true);
});

test("renaming existing labels retains a missing color, description, and restored CSS values", () => {
  const fields = { name: "New", color: "", description: "", parent: null };
  const existing = { id: "old", name: "Old", color: null, description: null, parent: null };
  assert.deepEqual(catalogChanges(fields, existing), { name: "New" });
  assert.deepEqual(catalogChanges({ ...fields, color: "rebeccapurple" }, { ...existing, color: "rebeccapurple" }), {
    name: "New",
  });
  assert.deepEqual(catalogChanges({ ...fields, parent: null }, { ...existing, parent: "previous" }), {
    name: "New",
    parent: null,
  });
  assert.deepEqual(catalogChanges(fields), fields);
});
