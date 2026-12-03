<?php

namespace App\Personal;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RecentVisits
{
    /** Called only after the caller has resolved the member and checked the entity's visibility. */
    public static function record(string $workspace, string $user, ?string $project, string $type, string $entity): void
    {
        DB::transaction(function () use ($workspace, $user, $project, $type, $entity): void {
            // Serialize a member's history, including inserts of different entities, before applying the shared limit.
            $member = DB::table('workspace_members')->where('workspace_id', $workspace)->where('member_id', $user)
                ->where('is_active', true)->whereNull('deleted_at')->lockForUpdate()->first(['id']);
            if (!$member) {
                return;
            }
            $history = DB::table('user_recent_visits')->where('workspace_id', $workspace)->where('user_id', $user)->whereNull('deleted_at');
            $identity = ['project_id' => $project, 'entity_name' => $type, 'entity_identifier' => $entity];
            $now = now()->format('Y-m-d H:i:s.u');
            $timestamp = ['visited_at' => $now, 'updated_at' => $now, 'updated_by_id' => $user];
            if (!(clone $history)->where($identity)->update($timestamp)) {
                DB::table('user_recent_visits')->insert($identity + $timestamp + [
                    'id' => (string) Str::uuid(), 'workspace_id' => $workspace, 'user_id' => $user,
                    'created_by_id' => $user, 'created_at' => $now,
                ]);
            }
            $overflow = (clone $history)->count() - 20;
            if ($overflow > 0) {
                $oldest = (clone $history)->orderBy('visited_at')->orderBy('id')->limit($overflow)->pluck('id');
                $history->whereIn('id', $oldest)->update(['deleted_at' => $now, 'updated_at' => $now, 'updated_by_id' => $user]);
            }
        }, 3);
    }
}
