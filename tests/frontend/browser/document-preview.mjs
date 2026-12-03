/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";

export function twoPagePdf() {
  return execFileSync(process.env.PHP_BINARY || "php", ["-r", `
    require "vendor/autoload.php";
    $pdf = new Dompdf\\Dompdf();
    $pdf->loadHtml('<p>First attachment page</p><p style="page-break-before:always">Second attachment page</p>');
    $pdf->render();
    echo $pdf->output();
  `]);
}

export async function checkPdfPreview(member, name, {trigger, retry = false} = {}) {
  const open = trigger ?? member.getByRole("button", { name: "プレビュー · " + name, exact:true });
  const dialog = member.getByRole("dialog", { name, exact:true });
  if (retry) await member.route(url => url.searchParams.get("preview") === "1",
    route => route.fulfill({ status:503, body:"" }), {times:1});
  await open.click();
  if (retry) {
    await dialog.getByRole("alert").waitFor();
    await dialog.getByRole("button", {name:/再試行|もう一度/}).click();
  }
  await dialog.locator('canvas[data-page="1"]').waitFor();
  await dialog.locator('[data-step="next"]').click();
  await dialog.locator('canvas[data-page="2"]').waitFor();
  await dialog.locator(".accessible-page-text").filter({hasText:"Second attachment page"}).waitFor({state:"attached"});
  assert.equal(await dialog.locator('[data-step="next"]').isDisabled(),true);
  await member.keyboard.press("Escape");
  await dialog.waitFor({state:"detached"});
  assert.ok(await open.evaluate(button => button === document.activeElement));
}
