import assert from "node:assert/strict";
import test from "node:test";
import { saveConfiguration } from "../../resources/js/admin/configuration.ts";

test("configuration save sends only changed fields with an administrator CSRF token", async () => {
  const requests = [];
  const request = async (path, init) => {
    requests.push(path);
    if (path.endsWith("/csrf/")) return Response.json({ csrf_token: "fixture-csrf" });
    assert.equal(init.method, "PATCH");
    assert.equal(init.headers["X-CSRF-TOKEN"], "fixture-csrf");
    assert.deepEqual(JSON.parse(init.body), { UNSPLASH_ACCESS_KEY: "updated" });
    return Response.json([{ key: "UNSPLASH_ACCESS_KEY", value: "updated" }]);
  };
  const result = await saveConfiguration({ UNSPLASH_ACCESS_KEY: "updated" }, request);
  assert.deepEqual(result, { UNSPLASH_ACCESS_KEY: "updated" });
  assert.deepEqual(requests, ["/api/instances/admins/csrf/", "/api/instances/configurations/"]);
});

test("a partial settings write cannot be reported as saved", async () => {
  await assert.rejects(
    saveConfiguration({ GITEA_HOST: "https://example.test" }, async (path) =>
      path.endsWith("/csrf/") ? Response.json({ csrf_token: "csrf" }) : Response.json([])
    ),
    /Incomplete/
  );
});

test("editing OAuth credentials preserves a saved secret until its replacement is entered", async () => {
  const { providerDraft, providerChanges } = await import("../../resources/js/admin/configuration.ts");
  const config = { GITHUB_CLIENT_SECRET: "existing", GITHUB_CLIENT_ID: "client", ENABLE_GITHUB_SYNC: "1" };
  const draft = providerDraft("github", config);
  assert.equal(draft.GITHUB_CLIENT_SECRET, "");
  assert.deepEqual(providerChanges("github", config, { ...draft, GITHUB_CLIENT_ID: "changed" }), { GITHUB_CLIENT_ID: "changed" });
  assert.deepEqual(providerChanges("github", config, { ...draft, GITHUB_CLIENT_SECRET: "replacement" }), { GITHUB_CLIENT_SECRET: "replacement" });
});
