import assert from "node:assert/strict";
import test from "node:test";
import {workingCount} from "../../resources/js/backtask/workdays.ts";

test("working days span DST, skip holidays once and count the inclusive last date",()=>{
  const calendar={workdays:[1,2,3,4,5],holidays:["2026-10-30","2026-10-30","2026-11-01"]};
  assert.equal(workingCount("2026-10-26","2026-11-02",calendar),5);
  assert.equal(workingCount("2026-10-30","2026-10-30",calendar),0);
  assert.equal(workingCount("2026-11-02","2026-11-02",calendar),1);
});
