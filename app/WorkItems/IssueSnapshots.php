<?php

namespace App\WorkItems;

use App\Personal\WorkspaceData;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IssueSnapshots
{
    private const COLUMNS = ['parent','state','estimate_point','name','priority','start_date','target_date','sequence_id','sort_order',
        'completed_at','archived_at','is_draft','external_source','external_id','type','cycle','assignees','labels','modules','meta'];
    private const LINKS = ['assignees'=>['issue_assignees','assignee_id'],'labels'=>['issue_labels','label_id'],'modules'=>['module_issues','module_id']];

    /** Save the final issue properties with its mutation, using the reference's ten-minute author window. */
    public static function record(ProjectAccess $access, string $id): void
    {
        self::recordForProject($access->project->workspace_id, $access->project->id, $access->actor, $id);
    }

    public static function recordForProject(string $workspace, string $project, string $actor, string $id, bool $imported = false): void
    {
        $scope = ['project_id'=>$project,'workspace_id'=>$workspace];
        $row = DB::table('issues')->where($scope)->where('id',$id)->firstOrFail();
        $data = array_intersect_key((array) $row, array_flip(self::COLUMNS));
        foreach (['parent','state','estimate_point','type'] as $field) {
            $data[$field] = $row->{$field.'_id'};
        }
        $identity = $scope + ['issue_id'=>$id];
        $cycle = DB::table('cycle_issues')->where($identity)->whereNull('deleted_at')->orderByDesc('created_at')->value('cycle_id');
        $data['cycle'] = $cycle;
        foreach (self::LINKS as $field => [$table,$column]) {
            $values = DB::table($table)->where($identity)->whereNull('deleted_at')->orderBy($column)->pluck($column)->all();
            $data[$field] = DB::getDriverName() === 'pgsql' ? '{'.implode(',',$values).'}' : json_encode($values,JSON_THROW_ON_ERROR);
        }
        $last = DB::table('issue_versions')->where($identity)->whereNull('deleted_at')->orderByDesc('last_saved_at')->orderByDesc('id')->first();
        $now = CarbonImmutable::now('UTC');
        $stamp = $now->format('Y-m-d H:i:s.u');
        if ($imported) {
            $data['activity_id'] = DB::table('issue_activities')->where($identity)->whereNull('deleted_at')
                ->orderByDesc('created_at')->orderByDesc('id')->value('id');
            $data['created_by_id'] = $row->created_by_id;
            $data['updated_by_id'] = $row->updated_by_id;
        }
        $data += ['updated_by_id'=>$actor,'last_saved_at'=>$stamp,'updated_at'=>$stamp];
        if ($last && $last->owned_by_id === $actor && CarbonImmutable::parse($last->last_saved_at)->gte($now->subMinutes(10))) {
            DB::table('issue_versions')->where($identity)->where('id',$last->id)->update($data);
            return;
        }
        DB::table('issue_versions')->insert($data + $identity + ['id'=>(string) Str::uuid(),'owned_by_id'=>$actor,
            'created_at'=>$stamp,'created_by_id'=>$actor,'properties'=>'{}','meta'=>'{}']);
    }

    public function __invoke(Request $request): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $issue = $request->route('issue');
        $current = DB::table('issues')->where('id',$issue)->where('workspace_id',$access->project->workspace_id)
            ->where('project_id',$access->project->id)->whereNull('deleted_at')->firstOrFail();
        $limited = $access->project->role === 5 && !$access->project->guest_view_all_features;
        abort_if($limited && $current->created_by_id !== $access->actor,403);
        $rows = DB::table('issue_versions')->where('workspace_id',$access->project->workspace_id)->where('project_id',$access->project->id)
            ->where('issue_id',$issue)->whereNull('deleted_at')->select('id','workspace_id','project_id','issue_id','last_saved_at','owned_by_id','created_at','updated_at','created_by_id','updated_by_id');
        $render = static fn ($row) => WorkspaceData::resource($row, [], ['workspace','project','issue','owned_by','created_by','updated_by']);
        if (!$id = $request->route('version')) {
            return ProjectCollection::page($request,$rows->orderByDesc('last_saved_at')->orderByDesc('id'),$render);
        }
        $row = $rows->addSelect(self::COLUMNS)->where('id',$id)->firstOrFail();
        foreach (array_keys(self::LINKS) as $field) {
            $value = $row->$field;
            $row->$field = str_starts_with($value,'{') ? array_values(array_filter(explode(',',trim($value,'{}')))) : json_decode($value,true,flags:JSON_THROW_ON_ERROR);
        }
        if ($limited && $row->parent && !WorkItemRead::query($access)->where('i.id',$row->parent)->exists()) {
            $row->parent = null;
        }
        $row->meta = json_decode($row->meta,flags:JSON_THROW_ON_ERROR);
        $row->is_draft = (bool) $row->is_draft;
        return response()->json($render($row));
    }
}
