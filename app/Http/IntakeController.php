<?php

namespace App\Http;

use App\WorkItems\ProjectAccess;
use App\WorkItems\ProjectCollection;
use App\WorkItems\WorkItemWrite;
use App\WorkItems\WorkItemRead;
use App\WorkItems\ProjectResourceProjection;
use App\Personal\WorkspaceData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\InputBag;

final class IntakeController
{
    public function __invoke(Request $request, WorkItemWrite $writer): Response
    {
        return DB::transaction(function () use ($request, $writer) {
            $access = ProjectAccess::resolve($request, !$request->isMethodSafe());
            $project = $access->project;
            $scope = ['workspace_id' => $project->workspace_id, 'project_id' => $project->id];
            abort_unless(DB::table('projects')->where('id', $project->id)->value('intake_view'), 404);
            $intake = DB::table('intakes')->where($scope)->whereNull('deleted_at')->orderByDesc('is_default')->firstOrFail();
            $rows = DB::table('intake_issues as n')->join('issues as i', function ($join) {
                $join->on('i.id', '=', 'n.issue_id')->on('i.project_id', '=', 'n.project_id')->on('i.workspace_id', '=', 'n.workspace_id');
            })->where('n.intake_id', $intake->id)->where('n.project_id', $project->id)->where('n.workspace_id', $project->workspace_id)
                ->whereNull('n.deleted_at')->whereNull('i.deleted_at')->select('n.*','i.name','i.sequence_id','i.description_html','i.priority','i.state_id','i.description_json')->selectRaw('CASE WHEN i.description_binary IS NULL THEN 0 ELSE 1 END AS description_binary');
            if ($project->role === 5 && !$project->guest_view_all_features) {
                $rows->where('n.created_by_id', $access->actor);
            }
            $render = self::resource(...);
            if ($access->external) {
                $rows->where(fn ($r) => $r->whereNull('n.snoozed_till')->orWhere('n.snoozed_till','>=',now()));
                $render = new ProjectResourceProjection($access,$request,function ($row) use ($access) {
                    $item = WorkItemRead::query($access, null, includeTriage: true)->where('i.id', $row->issue_id)->firstOrFail();
                    $record = WorkspaceData::resource($row, ['extra'], ['project','workspace','intake','issue','duplicate_to','created_by','updated_by']);
                    foreach (['name','sequence_id','description_html','priority','state_id','description_json','description_binary'] as $name) {
                        unset($record[$name]);
                    }
                    $record['issue_detail'] = WorkItemRead::resource($item, true);
                    $record['issue_detail']['description'] = json_decode($item->description_json);
                    $record['inbox'] = $row->intake_id;
                    return $record;
                });
            }
            $id = $request->route('entry');
            if ($request->isMethod('GET') && !$id) {
                $filter = $request->query('status', $access->external ? 'null' : '-2');
                abort_unless(is_string($filter), 400);
                $statuses = array_diff(explode(',', $filter), ['null']);
                abort_if(array_diff($statuses, ['-2','-1','0','1','2']), 400);
                if ($statuses) {
                    $rows->whereIn('n.status', $statuses);
                }
                if ($priority = $request->query('priority')) {
                    abort_unless(is_string($priority), 400);
                    $rows->whereIn('i.priority', explode(',', $priority));
                }
                $order = $request->query('order_by', '-issue__created_at');
                $columns = ['issue__sequence_id'=>'i.sequence_id','issue__updated_at'=>'i.updated_at','issue__created_at'=>'i.created_at'];
                $column = is_string($order) ? ($columns[ltrim($order, '-')] ?? null) : null;
                $rows->orderBy($column ?? 'i.created_at', !$column || str_starts_with($order, '-') ? 'desc' : 'asc')->orderBy('i.id');
                return ProjectCollection::page($request, $rows, $render);
            }
            $audit = ['updated_at' => now(), 'updated_by_id' => $access->actor];
            if ($request->isMethod('POST')) {
                $request->validate(['issue' => 'required|array:name,description_html,priority', 'issue.name' => 'required|string|max:255']);
                $triage = DB::table('states')->where($scope)->where('group', 'triage')->whereNull('deleted_at')->value('id');
                abort_unless($triage, 409, 'Intake state is unavailable.');
                $issue = $writer->save(self::issueRequest($request, $request->input('issue')), $triage);
                $id = $issue->id;
                DB::table('intake_issues')->insert($audit + $scope + ['id' => (string) Str::uuid(), 'issue_id' => $id,
                    'intake_id' => $intake->id, 'source' => 'IN_APP', 'status' => -2, 'created_at' => now(), 'created_by_id' => $access->actor, 'extra' => '{}']);
            }
            $rows->where('i.id', $id);
            $row = (clone $rows)->firstOrFail();
            if ($request->isMethod('DELETE')) {
                abort_unless($row->created_by_id === $access->actor || $project->role === 20 || $project->workspace_role === 20, 403);
                $retire = ['deleted_at' => now()] + $audit;
                DB::table('intake_issues')->where($scope)->where('id', $row->id)->update($retire);
                if (in_array((int) $row->status, [-2, -1, 0, 2], true)) {
                    DB::table('issues')->where($scope)->where('id', $row->issue_id)->update($retire);
                }
                return response()->noContent();
            }
            if ($request->isMethod('PATCH')) {
                $admin = $project->role === 20 || $project->workspace_role === 20;
                abort_unless($admin || $row->created_by_id === $access->actor, 403);
                abort_if(!$admin && $request->hasAny(['status','snoozed_till','duplicate_to']), 403);
                if ($request->has('issue')) {
                    $allowed = $project->role === 5 && !$admin ? 'name,description_html' : 'name,description_html,priority';
                    $input = $request->validate(['issue' => 'required|array:'.$allowed])['issue'];
                    $writer->save(self::issueRequest($request, $input), intakeIssueId: $id);
                    if (!$request->has('status')) {
                        return response()->json($render($rows->firstOrFail()));
                    }
                }
                $data = $request->validate(['status' => 'required|integer|in:-2,-1,0,1,2',
                    'snoozed_till' => 'required_if:status,0|nullable|date', 'duplicate_to' => 'required_if:status,2|nullable|uuid']);
                $status = (int) $data['status'];
                $wake = null;
                if ($status === 0) {
                    $timezone = DB::table('projects')->where('id', $project->id)->value('timezone');
                    $wake = \Carbon\CarbonImmutable::parse($data['snoozed_till'], $timezone)
                        ->setTimezone($timezone)->startOfDay()->utc();
                    if (!$wake->isFuture()) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['snoozed_till' => 'Choose a future day in the project timezone.']);
                    }
                }
                $duplicate = $status === 2 ? $data['duplicate_to'] : null;
                if ($duplicate) {
                    abort_unless($id !== $duplicate && DB::table('issues')->where($scope)->where('id', $duplicate)->whereNull('deleted_at')->whereNull('archived_at')->where('is_draft', false)
                        ->whereNotIn('state_id', DB::table('states')->select('id')->where($scope)->where('group', 'triage'))->exists(), 400);
                }
                DB::table('intake_issues')->where($scope)->where('id', $row->id)->update($audit + ['status' => $status,
                    'snoozed_till' => $wake?->format('Y-m-d H:i:s.uP'), 'duplicate_to_id' => $duplicate]);
                if ($status === 1 && (int) $row->status !== 1) {
                    $state = DB::table('states')->where($scope)->whereNull('deleted_at')->where('group', '!=', 'triage')->orderByDesc('default')->orderBy('sequence')->firstOrFail();
                    DB::table('issues')->where($scope)->where('id', $id)->update($audit + ['state_id' => $state->id, 'completed_at' => $state->group === 'completed' ? now() : null]);
                }
                $row = $rows->firstOrFail();
            }
            return response()->json($render($row), $access->external && $request->isMethod('POST') ? 201 : 200);
        }, 3);
    }

    private static function issueRequest(Request $request, array $input): Request
    {
        $copy = clone $request;
        $copy->setJson(new InputBag($input));
        $copy->replace($input);
        return $copy;
    }

    private static function resource(object $row): array
    {
        return ['id' => $row->id, 'status' => $row->status, 'snoozed_till' => $row->snoozed_till, 'source' => $row->source,
            'created_at' => $row->created_at, 'created_by' => $row->created_by_id, 'project' => $row->project_id,
            'duplicate_to' => $row->duplicate_to_id, 'workspace' => $row->workspace_id, 'updated_at' => $row->updated_at,
            'issue' => ['id' => $row->issue_id, 'project_id' => $row->project_id, 'workspace_id' => $row->workspace_id,
                'state_id' => $row->state_id, 'created_by' => $row->created_by_id, 'can_edit_description' => app(\App\WorkItems\WorkItemDescription::class)->canEdit($row), 'name' => $row->name, 'sequence_id' => $row->sequence_id, 'priority' => $row->priority,
                'description_html' => $row->description_html, 'description_display_html' => app(\App\WorkItems\WorkItemDescription::class)->html($row->description_html ?? '')]];
    }
}
