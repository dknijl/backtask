import assert from "node:assert/strict";
export async function checkBacktaskBatches(page, origin, projectUrl, projectApi) {
  await page.goto(origin+projectUrl+"issues/");
  const dialog=page.locator(".bt-batch-dialog");
  await page.getByRole("button",{name:"CSV登録"}).click();
  await dialog.locator("input[type=file]").setInputFiles({name:"issues.csv",mimeType:"text/csv",buffer:Buffer.from("件名,優先度\r\n新規の議題,高\r\n修正が必要,無効\r\n")});
  await dialog.getByRole("button",{name:"プレビュー"}).click();
  await dialog.getByRole("button",{name:"反映する (1)"}).click();
  await dialog.getByRole("status").filter({hasText:"反映済み 1 / 2"}).waitFor();
  await page.reload();
  await page.getByRole("button",{name:"前回の処理結果"}).click();
  const failed=dialog.getByRole("row").filter({hasText:"修正が必要"});
  await failed.locator("summary").click();
  await failed.getByLabel("優先度").fill("medium");
  await dialog.getByRole("button",{name:"反映する (1)"}).click();
  await dialog.getByRole("status").filter({hasText:"反映済み 2 / 2"}).waitFor();
  await dialog.locator("footer button").first().click();
  await page.goto(origin+projectUrl+"issues/?q="+encodeURIComponent("新規の議題"));
  await page.getByRole("button",{name:"一括更新"}).click();
  await dialog.getByLabel("検索結果すべてを選択").check();
  await dialog.getByLabel("優先度",{exact:true}).selectOption("urgent");
  await dialog.getByRole("button",{name:"プレビュー"}).click();
  await dialog.getByRole("row").filter({hasText:"新規の議題"}).waitFor();
  await dialog.getByRole("button",{name:"反映する (1)"}).click();
  await dialog.getByRole("status").filter({hasText:"反映済み 1 / 1"}).waitFor();
  const list=await (await page.request.get(origin+projectApi+"issues/?per_page=100")).json();
  assert.equal(list.results.filter(issue=>issue.name==="修正が必要").length,1);
  assert.deepEqual(list.results.filter(issue=>issue.name==="新規の議題").map(issue=>issue.priority),["urgent"]);
}
