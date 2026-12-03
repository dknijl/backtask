<?php

namespace App\Backtask;

use App\Auth\MemberSession;
use App\Workspaces\Workspaces;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OperationAudit
{
    public function handle(RequestHandled $event): void
    {
        $request=$event->request;
        if (in_array($request->method(),['GET','OPTIONS','HEAD'],true)) return;
        $route=$request->route();
        $slug=$route?->parameter('slug');
        if (!$slug) return;
        $uri=$route->uri();
        if (!preg_match('~^api/workspaces/\{slug\}/(?:backtask-(?:operations|teams|mode)|members|webhooks|projects/\{project\}/(?:shared-files|members|backtask-integrations))(?:/|$)~D',$uri)) return;
        $user=app(MemberSession::class)->user();
        if (!$user) return;
        $ws=Workspaces::visibleTo($user)->where('w.slug',$slug)->select('w.id')->value('w.id');
        if (!$ws || (!WorkspaceMode::enabled($ws) && !str_ends_with($uri,'backtask-mode'))) return;
        $target=null;
        foreach (['notice','team','item','id'] as $key) if (Str::isUuid($value=$route->parameter($key))) { $target=$value;break; }
        if (!$target && $event->response->getStatusCode()===201 && $event->response instanceof \Illuminate\Http\JsonResponse) {
            $result=$event->response->getData(true);
            if (is_array($result) && Str::isUuid($result['id']??null)) $target=$result['id'];
        }
        DB::table('backtask_audit_events')->insert(['id'=>(string)Str::uuid(),'workspace_id'=>$ws,'actor_id'=>$user->id,
            'project_id'=>$route->parameter('project'),'action'=>$request->method().' '.substr($uri,strlen('api/workspaces/{slug}/')),
            'target_id'=>$target,'status'=>$event->response->getStatusCode(),'created_at'=>now()->utc()->format('Y-m-d H:i:s.u')]);
    }
}
