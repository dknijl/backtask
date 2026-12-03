<?php

namespace App\Http;

use App\Webhooks\PinnedWebhook;
use App\Workspaces\WorkspaceAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class WorkspaceWebhooksController
{
    private const EVENTS = ['project','issue','module','cycle','issue_comment'];
    private const FIELDS = ['id','url','is_active','created_at','updated_at', ...self::EVENTS];

    public function __invoke(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $access = WorkspaceAccess::resolve($request, !$request->isMethodSafe());
            abort_unless($access->workspace->role === 20, 403);
            $rows = DB::table('webhooks')->where('workspace_id', $access->workspace->id)->whereNull('deleted_at')->where('is_internal', false)->where('version','!=',\App\Webhooks\ProjectHookScope::VERSION);
            $id = $request->route('hook');
            $row = $id ? (clone $rows)->where('id', $id)->firstOrFail(self::FIELDS) : null;
            if ($request->routeIs('web.webhook-logs','web.webhook-history')) {
                return response()->json(DB::table('webhook_logs')->where('webhook', $id)->orderByDesc('created_at')->limit(100)->get());
            }
            if ($request->isMethodSafe()) {
                return response()->json($row ?? $rows->orderByDesc('created_at')->get(self::FIELDS));
            }
            $audit = ['updated_at' => now(), 'updated_by_id' => $access->user->id];
            if ($request->isMethod('DELETE')) {
                $rows->where('id', $id)->update($audit + ['deleted_at' => now()]);
                return response()->noContent();
            }
            $secret = null;
            if ($request->routeIs('web.webhook-secret')) {
                $secret = Str::random(48);
                $rows->where('id', $id)->update($audit + ['secret_key' => $secret]);
            } else {
                $data = $request->validate(['url' => ($id ? 'sometimes|' : '').'required|url:http,https|max:2048',
                    ...array_fill_keys(['is_active',...self::EVENTS], 'sometimes|boolean')]);
                if (isset($data['url'])) {
                    try {
                        PinnedWebhook::resolve($data['url'], config('webhooks.allowed_hosts'), config('webhooks.allowed_ips'));
                    } catch (\InvalidArgumentException) {
                        abort(400, 'Invalid webhook destination.');
                    }
                    abort_if(DB::table('webhooks')->where('workspace_id',$access->workspace->id)->whereNull('deleted_at')->where('url', $data['url'])->when($id, fn ($q) => $q->where('id','!=',$id))->exists(),400);
                }
                if ($id) {
                    $rows->where('id', $id)->update($data + $audit);
                } else {
                    $secret = Str::random(48);
                    $id = (string) Str::uuid();
                    DB::table('webhooks')->insert($data + $audit + ['created_at' => now(), 'created_by_id' => $access->user->id,
                        'workspace_id' => $access->workspace->id,'id' => $id, 'is_active' => true, 'is_internal' => false,
                        'secret_key' => $secret, 'version' => 'v1'] + array_fill_keys(self::EVENTS, false));
                }
            }
            $result = $rows->where('id', $id)->firstOrFail(self::FIELDS);
            if ($secret) {
                $result->secret_key = $secret;
            }
            return response()->json($result, $request->isMethod('POST') && !$request->route('hook') ? 201 : 200, ['Cache-Control'=>'private, no-store']);
        }, 3);
    }
}
