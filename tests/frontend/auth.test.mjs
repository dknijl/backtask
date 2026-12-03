import assert from "node:assert/strict";
import test from "node:test";
import { getCsrfToken, loadAdminScreen } from "../../resources/js/auth/client.ts";

const reply = (session) => async (path) =>
  path === "/api/instances/" ? Response.json({ instance: { is_setup_done: true } }) : session;

test("session based forms request the CSRF token for their own guard", async () => {
  const visited = [];
  const request = async (path, options) => {
    visited.push(path);
    assert.equal(options.cache, "no-store");
    return Response.json({ csrf_token: "test-token" });
  };
  assert.equal(await getCsrfToken("web", request), "test-token");
  assert.equal(await getCsrfToken("admin", request), "test-token");
  assert.deepEqual(visited, ["/auth/get-csrf-token/", "/api/instances/admins/csrf/"]);
});

test("an empty instance offers first-admin registration", async () => {
  const screen = await loadAdminScreen(async (path) => {
    assert.equal(path, "/api/instances/");
    return Response.json({ instance: { is_setup_done: false } });
  });
  assert.deepEqual(screen, { screen: "setup" });
});

test("a configured instance distinguishes an absent session from an unavailable service", async () => {
  assert.deepEqual(await loadAdminScreen(reply(Response.json({ is_authenticated: false }))), { screen: "sign-in" });
  await assert.rejects(loadAdminScreen(reply(new Response("failure", { status: 503 }))));
  await assert.rejects(loadAdminScreen(reply(Response.json({}))));
  await assert.rejects(getCsrfToken("web", async () => Response.json({})));
});

test("an authenticated admin sees their own returned account", async () => {
  const user = { id: "id", email: "admin@example.test", display_name: "Admin" };
  const fetch = async (path) =>
    path === "/api/instances/"
      ? Response.json({ instance: { is_setup_done: true } })
      : Response.json({ is_authenticated: true, user });
  assert.deepEqual(await loadAdminScreen(fetch), { screen: "profile", user });
});
