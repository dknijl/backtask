<?php

namespace App\Workspaces;

use App\Auth\MemberSession;
use App\Auth\PlaneUser;
use App\WorkItems\ProjectAccess;
use Illuminate\Http\Request;

final readonly class WorkspaceAccess
{
    private function __construct(public object $workspace, public PlaneUser $user) {}

    public static function resolve(Request $request, bool $lock = false): self
    {
        if ($request->routeIs('external.*')) {
            $users = PlaneUser::query()->whereKey($request->attributes->get('key_user'))->where('is_active', true);
            $user = ($lock ? $users->lockForUpdate() : $users)->first();
        } else {
            $session = app(MemberSession::class);
            $user = $lock ? $session->lockedUser() : $session->user();
        }
        abort_unless($user, $request->routeIs('external.*') ? 403 : 401);
        $rows = Workspaces::visibleTo($user)->where('w.slug', $request->route('slug'));
        if ($request->attributes->get('key_workspace') !== null) {
            $rows->where('w.id', $request->attributes->get('key_workspace'));
        }
        $workspace = ($lock ? $rows->lockForUpdate() : $rows)->first();
        if (!$workspace) {
            ProjectAccess::denied();
        }
        return new self($workspace, $user);
    }
}
