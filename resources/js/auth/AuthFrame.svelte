<script lang="ts">
  import type { Snippet } from "svelte";
  import { t } from "../surface";
  import lockup from "./brand/plane-lockup.svg?url";
  import zerodha from "./brand/zerodha-logo.svg?url";
  import sony from "./brand/sony-logo.svg?url";
  import dolby from "./brand/dolby-logo.svg?url";
  import accenture from "./brand/accenture-logo.svg?url";
  import mark from "./brand/plane-logo.svg?url";
  import "../../css/auth.css";
  let {
    guard,
    children,
    signup = false,
    switchMode = false,
    legal = false,
    recovery = false,
  }: {
    guard: "web" | "space";
    children: Snippet;
    signup?: boolean;
    switchMode?: boolean;
    legal?: boolean;
    recovery?: boolean;
  } = $props();
  const home = $derived(guard === "space" ? location.pathname.split("/accounts/")[0].replace(/\/$/, "") + "/" : "/");
</script>
<div class="plane-original auth-frame" class:space-auth={guard === "space"} class:recovery class:bare-recovery={guard === "space" && recovery}>
  {#if !recovery || guard === "web"}<header class="auth-header"><a href={home} aria-label="Plane"><img src={lockup} alt="Plane" width="95" height="20"></a>
    {#if guard === "web" && switchMode}<div>{t(signup ? "auth.common.already_have_an_account" : "auth.common.new_to_plane")} <a href={(signup ? "/sign-in/" : "/sign-up/") + (recovery ? "" : location.search)}>{signup ? "Sign in" : "Sign up"}</a></div>{/if}
  </header>{/if}
  <div class="auth-middle"><div class="auth-form">{@render children()}
    {#if legal}<p class="auth-terms">{signup ? "By creating an account" : "By signing in"}, {guard === "web" ? "you understand and agree to" : "you agree to our"}<br/>
      {guard === "web" ? "our " : ""}<a href="https://plane.so/legals/terms-and-conditions" target="_blank" rel="noopener noreferrer">Terms of Service</a> and <a href="https://plane.so/legals/privacy-policy" target="_blank" rel="noopener noreferrer">Privacy Policy</a>.</p>{/if}
  </div></div>
  {#if guard === "web" && legal}<footer>Join 10,000+ teams building with Plane<div class="auth-brands">{#each [[zerodha,"Zerodha"],[sony,"Sony"],[dolby,"Dolby"],[accenture,"Accenture"]] as [src,label] (label)}<img {src} alt={label}/>{/each}</div></footer>
  {:else if guard === "space" && !recovery}<a class="powered" href="https://plane.so/" target="_blank" rel="noopener noreferrer"><img src={mark} width="18" alt=""/>Powered by <strong>Plane Publish</strong></a>{/if}
</div>
