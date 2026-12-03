import assert from "node:assert/strict";
import test from "node:test";
import {dayNumber, isoDay, rangeFor, hierarchy} from "../../resources/js/backtask/timeline.ts";

test("Gantt periods use UTC days and real month boundaries across leap years",()=>{
  const anchor=dayNumber("2024-02-29");
  assert.equal(isoDay(rangeFor(anchor,"week").start),"2024-02-26");
  assert.equal(isoDay(rangeFor(anchor,"month").end),"2024-07-31");
  assert.equal(rangeFor(anchor,"day").end-anchor,13);
});
test("Gantt trees keep filtered or cyclic imports visible and remove collapsed descendants",()=>{
  const items=[{id:"child",parent_id:"parent"},{id:"parent"},{id:"orphan",parent_id:"outside"},{id:"loop",parent_id:"loop"}];
  assert.deepEqual(hierarchy(items,[]).map(r=>[r.item.id,r.depth]),[["parent",0],["child",1],["orphan",0],["loop",0]]);
  assert.deepEqual(hierarchy(items,["parent"]).map(r=>r.item.id),["parent","orphan","loop"]);
});
