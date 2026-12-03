<?php

namespace App\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class InboxStateController
{
    public function __invoke(Request $request): Response
    {
        $data = $request->validate(['notification_id' => 'required|uuid', 'receiver_id' => 'required|uuid',
            'workspace_slug' => 'required|string|max:255', 'field' => 'required|in:read_at,archived_at',
            'present' => 'required|boolean:strict']);
        $workspace = DB::table('workspaces as w')->select('w.id')
            ->join('workspace_members as wm', 'wm.workspace_id', '=', 'w.id')
            ->join('users as u', 'u.id', '=', 'wm.member_id')
            ->where('w.slug', $data['workspace_slug'])->whereNull('w.deleted_at')->whereNull('wm.deleted_at')
            ->where('wm.member_id', $data['receiver_id'])->where('wm.is_active', true)->where('u.is_active', true)
            ->whereIn('wm.role', [5, 15, 20]);
        $matched = DB::table('notifications')->where('id', $data['notification_id'])
            ->where('receiver_id', $data['receiver_id'])->whereIn('workspace_id', $workspace)->whereNull('deleted_at')
            ->update([$data['field'] => $data['present'] ? now() : null,
                'updated_by_id' => $data['receiver_id'], 'updated_at' => now()]);
        return response()->noContent($matched ? 204 : 404);
    }
}
