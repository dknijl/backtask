<?php

namespace App\Backtask;

use App\Jobs\SendWebhook;
use App\Webhooks\PinnedWebhook;
use App\Webhooks\ProjectHookScope;
use App\Webhooks\WebhookPayload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

final class ProjectHooks
{
    private const EVENTS=['issue','issue_comment','project','module','cycle'];

    private function records(object $project)
    {
        return DB::table('webhooks')->where('workspace_id',$project->workspace_id)->where('version',ProjectHookScope::VERSION)
            ->whereNull('deleted_at')->whereIn('id',DB::table('project_webhooks')->where('project_id',$project->id)
                ->where('workspace_id',$project->workspace_id)->whereNull('deleted_at')->select('webhook_id'));
    }

    private function resource(object $hook): array
    {
        $url=parse_url($hook->url);
        $origin=$url['scheme'].'://'.$url['host'].(isset($url['port'])?':'.$url['port']:'');
        return ['id'=>$hook->id,'destination'=>$origin,'enabled'=>(bool)$hook->is_active,
            'events'=>array_values(array_filter(self::EVENTS,fn($event)=>(bool)$hook->$event))];
    }

    public function index(Request $request): Response
    {
        return response()->json($this->records(ProjectMailboxes::admin($request)->project)->orderBy('created_at')->get()->map($this->resource(...)));
    }

    public function save(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $access=ProjectMailboxes::admin($request);
            $project=$access->project;
            $id=$request->route('id');
            $records=$this->records($project);
            if ($id) {
                $records->where('id',$id);
                (clone $records)->lockForUpdate()->firstOrFail();
                if ($request->isMethod('DELETE')) {
                    $records->update(['is_active'=>false,'deleted_at'=>now(),'updated_by_id'=>$access->actor,'updated_at'=>now()]);
                    return response()->noContent();
                }
            }
            $required=$id?'sometimes|required':'required';
            $validated=$request->validate(['url'=>$required.'|url:http,https|max:1024','enabled'=>'sometimes|boolean',
                'events'=>$required.'|array|list|min:1','events.*'=>['required','distinct',Rule::in(self::EVENTS)]]);
            $audit=['updated_at'=>now(),'updated_by_id'=>$access->actor];
            $values=$audit;
            if (isset($validated['url'])) {
                $url=$validated['url'];
                abort_if(parse_url($url,PHP_URL_USER)!==null || parse_url($url,PHP_URL_FRAGMENT)!==null,422);
                try {
                    PinnedWebhook::resolve($url,config('webhooks.allowed_hosts'),config('webhooks.allowed_ips'));
                } catch (\InvalidArgumentException) {
                    abort(422,'登録できない送信先です。');
                }
                abort_if(DB::table('webhooks')->where('workspace_id',$project->workspace_id)->whereNull('deleted_at')
                    ->where('url',$url)->when($id,fn($q)=>$q->where('id','!=',$id))->exists(),422);
                $values['url']=$url;
                if ($id) {
                    foreach (['laravel_domain_webhook_deliveries','laravel_project_webhook_deliveries'] as $table) {
                        DB::table($table)->where('webhook_id',$id)->where('state','queued')->update(['state'=>'obsolete']);
                    }
                }
            }
            if (isset($validated['events'])) {
                foreach (self::EVENTS as $event) $values[$event]=in_array($event,$validated['events'],true);
            }
            if (isset($validated['enabled'])) $values['is_active']=$validated['enabled'];
            $secret=null;
            if ($id) {
                $records->update($values);
            } else {
                $secret=Str::random(48);
                $id=(string)Str::uuid();
                $stamp=$audit+['created_at'=>now(),'created_by_id'=>$access->actor,'workspace_id'=>$project->workspace_id];
                DB::table('webhooks')->insert($values+$stamp+['id'=>$id,'is_active'=>true,'is_internal'=>false,'secret_key'=>$secret,'version'=>ProjectHookScope::VERSION]);
                DB::table('project_webhooks')->insert($stamp+['id'=>(string)Str::uuid(),'webhook_id'=>$id,'project_id'=>$project->id]);
            }
            return response()->json($this->resource($records->where('id',$id)->firstOrFail())+($secret?['secret'=>$secret]:[]),
                $secret?201:200,['Cache-Control'=>'private, no-store']);
        });
    }

    public function test(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $access=ProjectMailboxes::admin($request);
            $hook=$this->records($access->project)->where('id',$request->route('id'))->lockForUpdate()->firstOrFail();
            abort_unless($hook->is_active && ProjectHookScope::canDeliver($hook),409);
            $id=(string)Str::uuid();
            $body=['event'=>'ping','action'=>'test','webhook_id'=>$hook->id,'workspace_id'=>$hook->workspace_id,
                'workspace_slug'=>$request->route('slug'),'data'=>['project'=>$access->project->id]];
            DB::table('laravel_domain_webhook_deliveries')->insert(['id'=>$id,'webhook_id'=>$hook->id,'state'=>'queued','payload'=>WebhookPayload::encode($body),'origin'=>config('instance.oauth_origin')]);
            Queue::connection('database')->pushOn('domain',new SendWebhook($id));
            return response()->json(['id'=>$id],202);
        });
    }

    public function history(Request $request): Response
    {
        $hook=$this->records(ProjectMailboxes::admin($request)->project)->where('id',$request->route('id'))->firstOrFail();
        $queued=0;
        foreach (['laravel_domain_webhook_deliveries','laravel_project_webhook_deliveries'] as $table) {
            $queued+=DB::table($table)->where('webhook_id',$hook->id)->whereIn('state',['queued','sending'])->count();
        }
        return response()->json(['queued'=>$queued,'attempts'=>DB::table('webhook_logs')->where('webhook',$hook->id)
            ->where('workspace_id',$hook->workspace_id)->orderByDesc('created_at')->orderByDesc('id')->limit(100)
            ->get(['id','event_type','request_method','response_status','retry_count','created_at'])]);
    }
}
