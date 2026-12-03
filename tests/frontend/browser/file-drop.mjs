import assert from "node:assert/strict";

export async function dropFiles(page, target, files, enabled = true, coordinates = {}) {
  const transfer = await page.evaluateHandle(items => {
    const data = new DataTransfer();
    for (const { name, type, bytes } of items) {
      data.items.add(new File([Uint8Array.from(atob(bytes), char => char.charCodeAt(0))], name, { type }));
    }
    return data;
  }, files.map(({ name, mimeType, buffer }) => ({ name, type: mimeType, bytes: buffer.toString("base64") })));
  try {
    const event = { dataTransfer: transfer, ...coordinates };
    await target.dispatchEvent("dragover", event);
    assert.equal(await target.evaluate(node => !!node.closest("[data-file-drop-active]")), enabled);
    await target.dispatchEvent("drop", event);
    assert.equal(await target.evaluate(node => !!node.closest("[data-file-drop-active]")), false);
  } finally {
    await transfer.dispose();
  }
}
