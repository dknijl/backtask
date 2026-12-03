<script lang="ts">
  import { toStore } from "svelte/store";
  import Providers from "../../../packages/blocks/src/auth/svelte/Providers.svelte";
  import { t } from "../surface";
  import google from "./brand/google-logo.svg?url";
  import github from "./brand/github-black.png?url";
  import githubDark from "./brand/github-dark.svg?url";
  import gitlab from "./brand/gitlab-logo.svg?url";
  import gitea from "./brand/gitea-logo.svg?url";
  let {
    flags,
    guard,
    signup,
    compact,
    divider,
    next,
  }: {
    flags: Record<string, unknown>;
    guard: "web" | "space";
    signup: boolean;
    compact: boolean;
    divider: boolean;
    next: string | null;
  } = $props();
  const options = toStore(() => ({
    compact,
    divider: divider ? t("common.or") : "",
    providers: [
      { id: "google", name: "Google", logo: google },
      {
        id: "github",
        name: "GitHub",
        logo: document.documentElement.dataset.theme?.startsWith("dark") ? githubDark : github,
      },
      { id: "gitlab", name: "GitLab", logo: gitlab },
      { id: "gitea", name: "Gitea", logo: gitea },
    ]
      .filter((provider) => flags["is_" + provider.id + "_enabled"])
      .map(({ id, name, logo }) => ({
        id,
        logo,
        text: (signup ? "Sign up" : "Sign in") + " with " + name,
        onClick: () =>
          location.assign(
            (guard === "space" ? "/auth/spaces/" : "/auth/") +
              id +
              "/" +
              (next ? "?" + new URLSearchParams({ next_path: next }) : "")
          ),
      })),
  }));
</script>
{#if $options.providers.length}<div class="member-providers"><Providers {options}/></div>{/if}
