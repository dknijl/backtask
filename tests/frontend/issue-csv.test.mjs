import test from "node:test";
import assert from "node:assert/strict";
import {parseCsv,guessField,mapCsv} from "../../resources/js/backtask/issue-csv.ts";
test("CSV maps localized or explicitly selected headers and retains quoted Japanese content",()=>{
  const rows=parseCsv('\uFEFF件名,優先度,状態\r\n"翻訳, ""確認""\n追記",高,未対応\r\n');
  assert.deepEqual(mapCsv(rows,rows[0].map(guessField),[{id:"first",name:"未対応"}]),[{name:'翻訳, "確認"\n追記',priority:"high",state_id:"first"}]);
  assert.throws(()=>mapCsv(rows,["name","name",""],[]));
});
test("malformed or truncated CSV cannot silently change row or column counts",()=>{
  for(const input of ['件名\n"未完','件名\n"閉じた"末尾','件名,状態\nA,B,C','件名,状態\n','件名\n'+Array(1001).fill("A").join("\n")])assert.throws(()=>parseCsv(input));
});
