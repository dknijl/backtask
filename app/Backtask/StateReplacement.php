<?php

namespace App\Backtask;

use App\Personal\ActivityInbox;
use App\Webhooks\DomainWebhooks;
use App\WorkItems\IssueSnapshots;
use App\WorkItems\ProjectAccess;
use App\WorkItems\ProjectTaxonomy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class StateReplacement
{
    public function __invoke(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $writing = !$request->isMethodSafe();
            $taxonomy = ProjectTaxonomy::resolve($request,$writing);
            $access = $taxonomy->access;
            abort_unless(WorkspaceMode::enabled($access->project->workspace_id),404);
            abort_unless($taxonomy->mayManage(),403);
            $source = $taxonomy->rows()->where('id',$request->route('record'))->firstOrFail();
            $scope = ['project_id'=>$access->project->id,'workspace_id'=>$access->project->workspace_id];
            $issues = DB::table('issues')->where($scope)->where('state_id',$source->id);
            $drafts = DB::table('draft_issues')->where($scope)->where('state_id',$source->id);
            $projectDefault = DB::table('projects')->where('id',$scope['project_id'])->where('workspace_id',$scope['workspace_id'])
                ->where('default_state_id',$source->id);
            $default = (bool) $source->default || (clone $projectDefault)->exists();
            $counts = ['active'=>0,'archived'=>0,'deleted'=>0,'drafts'=>0];
            $hash = hash_init('sha256');
            hash_update($hash, $source->id.'|'.$source->name.'|'.(int) $default);
            foreach ((clone $issues)->select('id','archived_at','deleted_at','is_draft')->orderBy('id')->cursor() as $issue) {
                $bucket = $issue->deleted_at ? 'deleted' : ($issue->archived_at ? 'archived' : ($issue->is_draft ? 'drafts' : 'active'));
                $counts[$bucket]++;
                hash_update($hash,$bucket.$issue->id);
            }
            foreach ((clone $drafts)->select('id','deleted_at')->orderBy('id')->cursor() as $draft) {
                $bucket = $draft->deleted_at ? 'deleted' : 'drafts';
                $counts[$bucket]++;
                hash_update($hash,$bucket.$draft->id);
            }
            $confirmation = hash_final($hash);
            $choices = $taxonomy->rows()->where('id','!=',$source->id)->orderBy('sequence')->orderBy('id')->get(['id','name','group','color']);
            if (!$writing) {
                return response()->json(['counts'=>$counts,'default'=>$default,'requires_replacement'=>true,'choices'=>$choices,'confirmation'=>$confirmation]);
            }
            if ($request->input('confirmation') !== $confirmation) {
                ProjectAccess::reject(['error'=>'対象の課題または状態が変わりました。件数を確認し直してください。'],409);
            }
            $targetId = $request->input('replacement');
            $target = is_string($targetId) ? $choices->firstWhere('id',$targetId) : null;
            if (!$target) {
                ProjectAccess::reject(['error'=>'このプロジェクトにある別の状態を選んでください。'],400);
            }
            foreach ((clone $issues)->orderBy('id')->lazyById(100) as $issue) {
                $this->moveIssue($access,$source,$target,$issue);
            }
            $drafts->update(['state_id'=>$target->id,'updated_by_id'=>$access->actor,'updated_at'=>now()]);
            $projectDefault->update(['default_state_id'=>$target->id]);
            if ($source->default) {
                $taxonomy->markDefault($target->id);
            }
            $taxonomy->rows()->where('id',$source->id)->update(['default'=>false,'deleted_at'=>now(),'updated_at'=>now(),'updated_by_id'=>$access->actor]);
            return response()->noContent();
        },3);
    }

    public function position(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $taxonomy = ProjectTaxonomy::resolve($request,true);
            abort_unless(WorkspaceMode::enabled($taxonomy->access->project->workspace_id),404);
            $direction = $request->validate(['direction'=>'required|in:up,down'])['direction'];
            $list = $taxonomy->rows()->orderBy('sequence')->orderBy('id')->get(['id','group','sequence']);
            $current = $list->firstWhere('id',$request->route('record')) ?? abort(404);
            $group = $list->where('group',$current->group)->values();
            $at = $group->search(fn ($state) => $state->id === $current->id);
            $next = $group->get($at + ($direction === 'up' ? -1 : 1));
            if ($next) {
                $order = $list->pluck('id')->all();
                $a = array_search($current->id,$order,true);
                $b = array_search($next->id,$order,true);
                [$order[$a],$order[$b]] = [$order[$b],$order[$a]];
                foreach ($order as $index => $id) {
                    $taxonomy->rows()->where('id',$id)->update(['sequence'=>15000+10000*$index,
                        'updated_at'=>now(),'updated_by_id'=>$taxonomy->access->actor]);
                }
            }
            return response()->noContent();
        },3);
    }

    private function moveIssue(ProjectAccess $access, object $from, object $to, object $issue): void
    {
        $scope = ['workspace_id'=>$access->project->workspace_id,'project_id'=>$access->project->id];
        $now = now();
        DB::table('issues')->where($scope)->where('id',$issue->id)->update(['state_id'=>$to->id,'updated_at'=>$now,'updated_by_id'=>$access->actor,
            'completed_at'=>$to->group === 'completed' ? ($issue->completed_at ?: $now) : null]);
        ActivityInbox::record($scope + ['id'=>(string) Str::uuid(),'issue_id'=>$issue->id,'created_at'=>$now,'updated_at'=>$now,
            'actor_id'=>$access->actor,'verb'=>'updated','field'=>'state','comment'=>'updated the state to','old_identifier'=>$from->id,'old_value'=>$from->name,
            'new_identifier'=>$to->id,'new_value'=>$to->name,'epoch'=>now()->timestamp,'attachments'=>'{}']);
        IssueSnapshots::record($access,$issue->id);
        if (!$issue->deleted_at && !$issue->archived_at && !$issue->is_draft) {
            DomainWebhooks::record($access,'issue',$issue->id,'updated',['state'=>[$from->id,$to->id]]);
        }
    }
}
