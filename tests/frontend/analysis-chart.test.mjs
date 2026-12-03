import assert from 'node:assert/strict';
import test from 'node:test';
import { chartPoints } from '../../resources/js/personal/trend.ts';
test('the trend uses a common vertical scale, including a single reporting period', () => {
  assert.deepEqual(chartPoints([0, 1, 4], 4), [[36,155],[306,120],[576,15]]);
  assert.deepEqual(chartPoints([0],0), [[300,155]]);
  assert.deepEqual(chartPoints([],0),[]);
});
import { csvText } from '../../resources/js/personal/chart-csv.ts';
test('spreadsheet exports keep labels, quotes and spreadsheet formula prefixes safe',()=>{
  assert.equal(csvText([['名前','件数'],['=1+2',3],['"試験"',null]]),'\uFEFF"名前","件数"\r\n"\'=1+2","3"\r\n"""試験""",""');
});
