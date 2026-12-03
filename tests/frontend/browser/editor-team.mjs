import assert from "node:assert/strict";

export async function editorTeam(a, b, origin) {
  async function post(ctx, path, data, form = false) {
    const csrfPath = path.includes("admins/") ? "/api/instances/admins/csrf/" : "/auth/get-csrf-token/";
    const token = (await (await ctx.request.get(origin + csrfPath)).json()).csrf_token;
    const res = await ctx.request.post(origin + path, {
      headers: { "X-CSRF-TOKEN": token, Origin: origin, Accept: "application/json" },
      ...(form ? { form: { ...data, csrfmiddlewaretoken: token } } : { data }),
    });
    assert.ok(res.ok(), path + " " + res.status() + " " + (await res.text()).slice(0, 250));
    return res;
  }
  const first = { email: "writer@example.test", password: "Example-Password-31-Only!" },
    second = { email: "editor@example.test", password: first.password };
  await post(
    a,
    "/api/instances/admins/sign-up/",
    { ...first, first_name: "結衣", last_name: "佐藤", company_name: "チーム" },
    true
  );
  await post(a, "/auth/sign-in/", first, true);
  await post(b, "/auth/sign-up/", second, true);
  const person = (await (await b.request.get(origin + "/api/users/session/")).json()).user;
  const slug = "editor-team",
    base = "/api/workspaces/" + slug + "/";
  await post(a, "/api/workspaces/", { slug, name: "編集チーム", organization_size: "2-10" });
  await post(a, base + "members/", { email: second.email, role: 15 });
  const project = await (
    await post(a, base + "projects/", { name: "ドキュメント", identifier: "DOC", page_view: true })
  ).json();
  await post(a, base + "projects/" + project.id + "/members/", { members: [{ member_id: person.id, role: 15 }] });
  await post(a, base + "projects/" + project.id + "/issues/", { name: "編集者レビュー" });
  return { slug, project, person, base };
}
