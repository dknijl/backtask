export async function openIssueForm(page, edit = false) {
  const issue = page.locator(".issue-surface");
  const actions=edit ? issue : issue.locator(".issue-project-bar");
  await actions.getByRole("button", { name: edit ? "課題を編集" : "課題を追加", exact: true }).click();
  const form = page.getByRole("dialog").locator("form.issue-editor");
  await form.waitFor();
  return form;
}
