<?php

namespace App\Space;

use App\WorkItems\WorkItemDescription;
use App\WorkItems\WorkItemRead;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PublicIntakeIssues
{
    public static function query(object $board): Builder
    {
        return WorkItemRead::inWorkspace($board->workspace_id, includeTriage:true)->where('i.project_id',$board->entity_identifier)
            ->join('intake_issues as n',fn ($j) => $j->on('n.issue_id','=','i.id')->on('n.project_id','=','i.project_id')->on('n.workspace_id','=','i.workspace_id'))
            ->where('n.intake_id',$board->intake_id)->whereNull('n.deleted_at')
            ->addSelect('n.id as bridge_id','n.status as intake_status','n.snoozed_till','n.source','n.duplicate_to_id','n.created_by_id as submitter',
                's.name as state_name','s.color as state_color');
    }

    public static function resources(object $board, Collection $rows): Collection
    {
        $project = PublishedBoard::publicSettings($board)['project_details'];
        $scope = ['workspace_id'=>$board->workspace_id,'project_id'=>$board->entity_identifier];
        $labelIds = $rows->flatMap(fn ($row) => json_decode($row->labels ?? '[]',true) ?: [])->unique();
        $userIds = $rows->flatMap(fn ($row) => json_decode($row->assignees ?? '[]',true) ?: [])->unique();
        $labels = DB::table('labels')->where($scope)->whereNull('deleted_at')->whereIn('id',$labelIds)->get(['id','name','color'])->keyBy('id');
        $users = DB::table('users as u')->whereIn('u.id',$userIds)->where('u.is_active',true)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('project_members as pm')->whereColumn('pm.member_id','u.id')
                ->where('pm.project_id',$board->entity_identifier)->where('pm.workspace_id',$board->workspace_id)->where('pm.is_active',true)->whereNull('pm.deleted_at'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('workspace_members as wm')->whereColumn('wm.member_id','u.id')
                ->where('wm.workspace_id',$board->workspace_id)->where('wm.is_active',true)->whereNull('wm.deleted_at'))
            ->get(['u.id','u.first_name','u.last_name','u.display_name','u.avatar','u.avatar_asset_id','u.is_bot'])->keyBy('id');
        $users->each(function ($user) {
            $user->avatar_url=$user->avatar_asset_id ? '/api/assets/v2/static/'.$user->avatar_asset_id.'/' : $user->avatar;
            $user->is_bot=(bool)$user->is_bot;
            unset($user->avatar_asset_id);
        });
        $duplicates=PublishedBoard::items($board)->whereIn('i.id',$rows->pluck('duplicate_to_id')->filter())
            ->select('i.id')->pluck('i.id')->flip();
        return $rows->map(function ($row) use ($project,$labels,$users,$duplicates,$board) {
            $labelDetails=$labels->only(json_decode($row->labels ?? '[]',true) ?: [])->values();
            $assignees=$users->only(json_decode($row->assignees ?? '[]',true) ?: [])->values();
            $data=array_intersect_key((array)$row,array_flip(['id','name','priority','sequence_id','sort_order','start_date','target_date',
                'completed_at','archived_at','created_at','updated_at','deleted_at','description_stripped','sub_issues_count']));
            return $data + ['project'=>$row->project_id,'workspace'=>$row->workspace_id,'created_by'=>$row->created_by_id,
                'updated_by'=>$row->updated_by_id,'submitted_by'=>$row->submitter,'state'=>$row->state_id,'parent'=>$row->visible_parent_id,'type'=>$row->type_id,
                'estimate_point'=>$row->estimate_point_id,'is_draft'=>(bool)$row->is_draft,'description_html'=>app(WorkItemDescription::class)->html($row->description_html ?? ''),
                'description_rendered'=>PublicDescription::render($row->description_html, $board->anchor),
                'description_json'=>json_decode($row->description_json), 'can_edit_description'=>app(WorkItemDescription::class)->canEdit($row),
                'labels'=>$labelDetails->pluck('id'),'assignees'=>$assignees->pluck('id'),'label_details'=>$labelDetails,'assignee_details'=>$assignees,
                'project_detail'=>$project,'state_detail'=>['id'=>$row->state_id,'name'=>$row->state_name,'group'=>$row->state_group,'color'=>$row->state_color],
                'issue_intake'=>[['id'=>$row->bridge_id,'status'=>(int)$row->intake_status,'snoozed_till'=>$row->snoozed_till,
                    'duplicate_to'=>$row->duplicate_to_id && $duplicates->has($row->duplicate_to_id) ? $row->duplicate_to_id : null,'source'=>$row->source]]];
        });
    }
}
