<?php

namespace App\Personal;

use App\Backtask\WorkspaceMode;
use Illuminate\Support\Facades\DB;

final class DepartedMember
{
    public static function visible(object $workspace, string $person): bool
    {
        if ($workspace->role < 15 || !WorkspaceMode::enabled($workspace->id)) {
            return false;
        }

        return DB::table('workspace_members as m')->join('users as u', 'u.id', '=', 'm.member_id')
            ->where('m.workspace_id', $workspace->id)->where('m.member_id', $person)->where('u.is_bot', false)
            ->where(fn ($rows) => $rows->whereNotNull('m.deleted_at')->orWhere('m.is_active', false)->orWhere('u.is_active', false))->exists();
    }
}
