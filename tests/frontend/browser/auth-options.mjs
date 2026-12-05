import assert from "node:assert/strict";

export async function checkAuthOptions(admin, origin) {
  const client = admin.request;
  const config = origin + "/api/instances/configurations/";
  const csrf = (await (await client.get(origin + "/api/instances/admins/csrf/")).json()).csrf_token;
  const session = await (await client.get(origin + "/api/instances/admins/session/")).json();
  const rows = await (await client.get(config)).json();
  const flags = { IS_GOOGLE_ENABLED: "1", ENABLE_EMAIL_PASSWORD: "1", ENABLE_MAGIC_LINK_LOGIN: "0" };
  const original = Object.fromEntries(
    rows.filter((row) => Object.hasOwn(flags, row.key)).map((row) => [row.key, row.value])
  );
  const update = async (data) =>
    assert.ok((await client.patch(config, { data, headers: { "X-CSRF-TOKEN": csrf, Origin: origin } })).ok());
  const visitor = await admin.context().browser().newContext();
  const page = await visitor.newPage();
  const next = "/restore/?filter=one&view=two";
  try {
    await update(flags);
    await page.goto(origin + "/?" + new URLSearchParams({ next_path: next }));
    const provider = page.getByRole("button", { name: "Sign in with Google" });
    await provider.waitFor();
    assert.equal(await provider.locator("img").count(), 1);
    await page.locator("input[name=email]").fill(session.user.email);
    await page.locator("form button").click();
    await page.locator("input[name=password]").fill("incorrect-disposable-fixture-password");
    const response = page.waitForResponse((r) => r.request().method() === "POST" && r.url().endsWith("/auth/sign-in/"));
    await page.locator("button[type=submit]").click();
    assert.equal((await response).status(), 422);
    await page.getByRole("alert").waitFor();
    assert.equal(new URL(page.url()).searchParams.get("next_path"), next);
    assert.equal(await page.locator("input[name=password]").inputValue(), "incorrect-disposable-fixture-password");
    assert.equal(await page.locator("input[name=email]").inputValue(), session.user.email);
    await page.locator("input[name=password]").waitFor();
    assert.equal(await page.locator("[role=alert]").innerText(), "Authentication failed. Please try again.");
    await page.goto(
      origin + "/spaces/?" + new URLSearchParams({ email: session.user.email, error_code: "5090", next_path: next })
    );
    await page.locator("input[name=code]").waitFor();
    assert.equal(await page.locator("input[name=next_path]").inputValue(), next);
    await update({ ...flags, ENABLE_EMAIL_PASSWORD: "0" });
    await page.goto(origin + "/spaces/?" + new URLSearchParams({ next_path: next }));
    const only = page.getByRole("button", { name: "Sign up with Google" });
    await only.waitFor();
    assert.equal(await page.locator("input[name=email]").count(), 0);
    let callback;
    await page.route("**/auth/spaces/google/**", async (route) => {
      callback = new URL(route.request().url());
      await route.fulfill({ status: 200, contentType: "text/plain", body: "Local OAuth entry fixture" });
    });
    await only.click();
    assert.equal(callback.pathname, "/auth/spaces/google/");
    assert.equal(callback.searchParams.get("next_path"), next);
  } finally {
    await update(original);
    await visitor.close();
  }
}
