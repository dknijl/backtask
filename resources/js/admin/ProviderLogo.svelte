<script lang="ts">
  import type { Provider } from "./configuration";
  import google from "../auth/brand/google-logo.svg";
  import github from "../auth/brand/github-dark.svg";
  import gitlab from "../auth/brand/gitlab-logo.svg";
  import gitea from "../auth/brand/gitea-logo.svg";
  let { provider }: { provider: Provider } = $props();
  const logos = { google, github, gitlab, gitea };
</script>
<span class="provider-logo"><img src={logos[provider]} width="24" height="24" alt="" class:github={provider === "github"} /></span>
