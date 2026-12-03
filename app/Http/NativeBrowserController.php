<?php

namespace App\Http;

use App\Auth\BrowserIdentity;
use App\Auth\MemberSession;
use App\Auth\PlaneUser;
use App\Auth\ReturnPath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class NativeBrowserController
{
    public function web(Request $request, MemberSession $session): Response
    {
        if ($request->routeIs('web.home') && $request->wantsJson()) {
            return response()->json(['status' => 'OK']);
        }
        $user = $session->user();
        $path = '/'.ltrim($request->getRequestUri(), '/');
        if (!$user && $request->routeIs('web.home') && !DB::table('instances')->whereNull('deleted_at')
            ->latest('created_at')->value('is_setup_done')) {
            return redirect(config('plane.admin_url'));
        }
        if (!$user && !$request->is('/', 'sign-in', 'sign-up', 'workspace-invitations', 'project-invitations')) {
            return redirect('/?'.http_build_query(['next_path' => $path]));
        }
        $next = ReturnPath::local($request->query('next_path'));
        if ($user && $request->is('/') && $next !== '' && parse_url($next, PHP_URL_PATH) !== '/') {
            return redirect($next);
        }
        if ($user && $request->is('/', 'sign-up', 'sign-in') && !($request->is('/') && $request->query('view') === 'workspaces')) {
            return $this->landing($request, $user);
        }
        if ($user && ($request->routeIs('web.onboarding') || ($request->routeIs('web.set-password') && !$user->is_password_autoset))) {
            $destination = $this->landing($request, $user, onlyWhenOnboarded: true);
            if ($destination) {
                return $destination;
            }
        }
        $screen = match (true) {
            $request->routeIs('web.invitations') => 'invitations',
            $request->routeIs('web.project-invitations') => 'project-invitation',
            $request->is('workspace-invitations') => 'workspace-invitation',
            !$user => 'sign-in',
            $request->routeIs('web.onboarding') => 'onboarding',
            $request->routeIs('web.set-password') => 'set-password',
            $request->routeIs('web.profile-tab') => 'profile',
            $request->is('settings/profile') => 'profile',
            $request->is('create-workspace') => 'create-workspace',
            $request->routeIs('web.members') => 'members',
            $request->routeIs('web.workspace-settings') => 'workspace-settings',
            $request->routeIs('web.workspace-exports') => 'workspace-exports',
            $request->routeIs('web.api-tokens') => 'api-tokens',
            $request->routeIs('web.workspace') => 'dashboard',
            $request->route('workspaceSlug') !== null => 'projects',
            default => 'workspaces',
        };
        $boot = ['screen' => $screen, 'locale' => 'ja'];
        if ($screen === 'profile') {
            $boot['section'] = $request->route('tab') ?? 'general';
        }
        if (in_array($screen, ['dashboard', 'projects', 'members', 'workspace-settings', 'workspace-exports'], true)) {
            $workspace = \App\Workspaces\Workspaces::visibleTo($user)->where('w.slug', $request->route('workspaceSlug'))->first();
            abort_unless($workspace, 404);
            if (in_array($screen, ['workspace-settings', 'workspace-exports', 'members'], true)) {
                abort_unless($workspace->role >= 15, 403);
            }
            $boot['workspaceSlug'] = $workspace->slug;
            $boot['workspaceRole'] = $workspace->role;
        }
        if ($user) {
            $boot['user'] = BrowserIdentity::serialize($user);
            $boot['locale'] = DB::table('profiles')->where('user_id', $user->id)->value('language') ?: 'ja';
        }
        return response()->view('surface', ['surface' => 'web', 'boot' => $boot], headers: ['Cache-Control' => 'private, no-store']);
    }

    private function landing(Request $request, PlaneUser $user, bool $onlyWhenOnboarded = false): ?RedirectResponse
    {
        $profile = DB::table('profiles')->where('user_id', $user->id)->first();
        $steps = json_decode($profile?->onboarding_step ?? '{}', true) ?: [];
        $complete = $profile?->is_onboarded || !array_diff(
            ['profile_complete', 'workspace_create', 'workspace_invite', 'workspace_join'], array_keys(array_filter($steps))
        );
        if (!$complete && $onlyWhenOnboarded) {
            return null;
        }
        $next = ReturnPath::local($request->query('next_path'));
        if ($next !== '' && !in_array(rtrim((string) parse_url($next, PHP_URL_PATH), '/'), ['', '/'.$request->path()], true)) {
            return redirect($next);
        }
        if (!$complete) {
            return redirect('/onboarding/');
        }
        $home = \App\Workspaces\Workspaces::homeWorkspace($user, $profile?->last_workspace_id);
        return redirect($home ? '/'.rawurlencode($home->slug).'/' : '/create-workspace/');
    }

    public function recovery(Request $request, MemberSession $session): Response
    {
        $space = $request->is(trim(config('plane.space_path'), '/').'/accounts/*');
        if (!$space && ($user = $session->user())) {
            return $this->landing($request, $user);
        }
        $surface = $space ? 'space' : 'web';
        $boot = ['screen' => $request->is('*/reset-password') ? 'reset-password' : 'forgot-password',
            'locale' => 'ja', 'guard' => $surface, 'spacePath' => '/'.config('plane.space_path')];
        return response()->view('surface', ['surface' => $surface, 'boot' => $boot],
            headers: ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'origin']);
    }

    public function space(Request $request, MemberSession $session): Response
    {
        $user = $session->user();
        $next = ReturnPath::local($request->query('next_path'));
        if ($user && str_starts_with($next, '/'.trim(config('plane.space_path'), '/').'/issues/')) {
            return redirect($next);
        }
        $boot = ['screen' => 'space-home', 'locale' => 'ja', 'spacePath' => '/'.config('plane.space_path')];
        if ($user) {
            $boot['user'] = BrowserIdentity::serialize($user);
            $boot['locale'] = DB::table('profiles')->where('user_id', $user->id)->value('language') ?: 'ja';
        }
        return response()->view('surface', ['surface' => 'space', 'boot' => $boot], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function admin(Request $request): Response
    {
        // The HttpOnly admin cookie is scoped to /api/instances. The client obtains its identity there.
        return response()->view('surface', ['surface' => 'admin', 'boot' => [
            'screen' => 'admin-sign-in', 'locale' => 'ja', 'adminPath' => '/'.config('plane.admin_path'),
            'section' => $request->route('section') ?? 'general', 'provider' => $request->route('provider'),
        ]],
            headers: ['Cache-Control' => 'private, no-store']);
    }
}
