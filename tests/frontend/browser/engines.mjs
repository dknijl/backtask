import assert from "node:assert/strict";
import { chromium, firefox, webkit } from "playwright-core";

export async function launchBrowser() {
  const name = process.env.PLANE_TEST_ENGINE || "chromium";
  const browser = { chromium, firefox, webkit }[name];
  assert.ok(browser, "Unsupported browser: " + name);
  if (process.env.PLANE_TEST_BROWSER_WS) {
    return browser.connect(process.env.PLANE_TEST_BROWSER_WS, { exposeNetwork: "<loopback>" });
  }
  return browser.launch(name === "chromium" ? { channel: process.env.PLANE_TEST_BROWSER_CHANNEL } : {});
}

export async function downloadBytes(download) {
  assert.equal(await download.failure(), null);
  const stream = await download.createReadStream();
  const chunks = [];
  for await (const chunk of stream) chunks.push(chunk);
  return Buffer.concat(chunks);
}
