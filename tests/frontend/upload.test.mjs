import assert from "node:assert/strict";
import test from "node:test";
import { AssetUpload } from "../../resources/js/assets/upload.ts";

test("a failed attachment confirmation retries without transferring bytes twice", async () => {
  const calls = [];
  let attempts = 0;
  const request = async (url, options) => {
    const method = options.method ?? "GET";
    calls.push([method, url]);
    if (url.endsWith("/get-csrf-token/")) return Response.json({ csrf_token: "test-token" });
    if (url === "/attachments/") {
      assert.equal(JSON.parse(options.body).entity_identifier, "issue");
      return Response.json({ asset_id: "file", upload_data: { url: "/storage", fields: { key: "tenant/image.png" } } });
    }
    if (url === "/storage") {
      assert.equal(options.body.get("key"), "tenant/image.png");
      assert.equal(await options.body.get("file").text(), "image-bytes");
      return new Response(null, { status: 204 });
    }
    assert.equal(url, "/attachments/file/");
    return new Response(null, { status: ++attempts === 1 ? 503 : 204 });
  };
  const upload = new AssetUpload(
    "/attachments/",
    { entity_type: "ISSUE_ATTACHMENT", entity_identifier: "issue" },
    new File(["image-bytes"], "image.png", { type: "image/png" })
  );
  await assert.rejects(upload.submit(request));
  await upload.submit(request);
  assert.equal(calls.filter(([method, path]) => method === "POST" && path === "/storage").length, 1);
  assert.equal(calls.filter(([method]) => method === "PATCH").length, 2);
});

test("workspace logo uses only the workspace grant and only confirms after the signed upload succeeds", async () => {
  const file = new File(["image"], "team.png", { type: "image/png" });
  const path = "/api/assets/v2/workspaces/team/";
  const upload = new AssetUpload(path, { entity_type: "WORKSPACE_LOGO" }, file);
  let transfer = 0,
    confirm = 0;
  const request = async (url, options) => {
    if (url.endsWith("/get-csrf-token/")) return Response.json({ csrf_token: "proof" });
    if (url === path) {
      assert.deepEqual(JSON.parse(options.body), {
        entity_type: "WORKSPACE_LOGO",
        name: file.name,
        size: file.size,
        type: file.type,
      });
      return Response.json({ asset_id: "logo", upload_data: { url: "/signed", fields: { key: "logo.png" } } });
    }
    if (url === "/signed") {
      assert.equal(options.body.get("file").name, file.name);
      return new Response(null, { status: ++transfer === 1 ? 503 : 204 });
    }
    assert.equal(options.method, "PATCH");
    assert.equal(url, path + "logo/");
    confirm++;
    return new Response(null, { status: 204 });
  };
  await assert.rejects(upload.submit(request));
  assert.equal(confirm, 0);
  await upload.submit(request);
  assert.equal(confirm, 1);
});
