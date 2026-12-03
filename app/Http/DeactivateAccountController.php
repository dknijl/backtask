<?php

namespace App\Http;

use App\Auth\MemberSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class DeactivateAccountController
{
    public function __invoke(Request $request, MemberSession $session): Response
    {
        return DB::transaction(function () use ($request, $session) {
            $user = $session->lockedUser() ?? abort(401);
            if (DB::table('instance_admins')->where('user_id', $user->id)->whereNull('deleted_at')->exists()) {
                return response()->json(['error' => 'You cannot deactivate your account since you are an instance admin'], 400);
            }
            foreach (['workspace', 'project'] as $scope) {
                $table = $scope.'_members';
                $foreign = $scope.'_id';
                $groups = DB::table($table)->where('member_id', $user->id)->where('is_active', true)
                    ->whereNull('deleted_at')->orderBy($foreign)->pluck($foreign);
                foreach ($groups as $id) {
                    DB::table($scope.'s')->where('id', $id)->lockForUpdate()->first(['id']);
                    $peers = DB::table($table)->where($foreign, $id)->where('is_active', true)->whereNull('deleted_at');
                    if ((clone $peers)->where('member_id', $user->id)->where('role', 20)->exists()
                        && (clone $peers)->where('member_id', '!=', $user->id)->exists()
                        && !(clone $peers)->where('member_id', '!=', $user->id)->where('role', 20)->exists()) {
                        return response()->json(['error' => "You cannot deactivate account as you are the only admin in some {$scope}s."], 400);
                    }
                }
            }
            $now = now();
            foreach (['workspace_members', 'project_members'] as $table) {
                DB::table($table)->where('member_id', $user->id)->whereNull('deleted_at')->where('is_active', true)
                    ->update(['is_active' => false, 'updated_at' => $now, 'updated_by_id' => $user->id]);
            }
            DB::table('workspace_member_invites')->where('email', $user->email)->whereNull('deleted_at')
                ->update(['deleted_at' => $now, 'updated_at' => $now, 'updated_by_id' => $user->id]);
            DB::table('profiles')->where('user_id', $user->id)->update(['last_workspace_id' => null, 'is_tour_completed' => false,
                'is_onboarded' => false, 'onboarding_step' => json_encode(array_fill_keys([
                    'workspace_join', 'profile_complete', 'workspace_create', 'workspace_invite',
                ], false)), 'updated_at' => $now]);
            $user->forceFill(['password' => '!'.Str::random(40), 'is_password_autoset' => true, 'is_active' => false,
                'last_logout_time' => $now, 'last_logout_ip' => $request->ip()])->save();
            // Existing sessions in other browsers carry a tag derived from the prior password.
            $session->revoke();
            DB::table('laravel_account_notices')->insert(['id' => (string) Str::uuid(), 'kind' => 'deactivated',
                'recipient' => $user->email, 'site' => config('plane.web_url')]);
            return response()->noContent()->withCookie(Cookie::create(MemberSession::COOKIE, '', 1, '/',
                config('session.domain'), config('plane.member_cookie_secure'), true));
        }, 3);
    }
}
