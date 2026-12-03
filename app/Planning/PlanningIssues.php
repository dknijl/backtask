<?php

namespace App\Planning;

use App\Webhooks\DomainWebhooks;
use App\WorkItems\WorkItemController;
use App\WorkItems\WorkItemRead;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class PlanningIssues
{
    public function read(Request $request, WorkItemController $items): JsonResponse
    {
        $group = PlanningGroup::resolve($request);
        $row = $group->find($request->route('group'));
        $links = $group->rows($group->entity.'_issues')->where($group->entity.'_id', $row->id);
        $query = WorkItemRead::query($group->access)->whereIn('i.id', $links->select('issue_id'));
        if ($id = $request->route('issue')) {
            return response()->json(WorkItemRead::resource($query->where('i.id', $id)->firstOrFail(), false));
        }
        return $items->filteredList($request, $group->access, $query);
    }

    public function cycleLink(Request $request): JsonResponse
    {
        $group = PlanningGroup::resolve($request, allowGuest: true);
        $cycle = $group->find($request->route('group'));
        $issue = WorkItemRead::one($group->access,'id',$request->route('issue'));
        $link = $group->rows('cycle_issues')->where('cycle_id',$cycle->id)->where('issue_id',$issue->id)->firstOrFail();
        $render = new \App\WorkItems\ProjectResourceProjection($group->access,$request,fn ($row) =>
            \App\Personal\WorkspaceData::resource($row,[],['cycle','workspace','issue','project','created_by','updated_by']));
        return response()->json($render($link));
    }

    public function assign(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $group = PlanningGroup::resolve($request, true);
            $row = $group->find($request->route('group'));
            if ($request->isMethod('DELETE')) {
                $id = $request->route('issue');
                $this->detach($group, $row, $id);
                return response()->noContent();
            }
            if ($row->archived_at || ($group->entity === 'cycle' && $row->end_date && CarbonImmutable::parse($row->end_date)->isPast())) {
                return response()->json(['error' => 'This '.$group->entity.' cannot accept new issues.'], 400);
            }
            $validator = Validator::make($request->all(), ['issues' => ['required', 'array', 'min:1'], 'issues.*' => ['uuid']]);
            if ($validator->fails()) {
                return response()->json(['error' => 'Issues are required'], 400);
            }
            $ids = WorkItemRead::query($group->access)->whereIn('i.id', $request->input('issues'))->orderBy('i.id')->pluck('i.id');
            foreach ($ids as $id) {
                $this->attach($group, $row, $id);
            }
            if ($group->access->external) {
                $links = $group->rows($group->entity.'_issues')->where($group->entity.'_id', $row->id)->orderByDesc('created_at')->get();
                foreach ($links as $link) {
                    foreach (['project', 'workspace', 'issue', 'created_by', 'updated_by', $group->entity] as $field) {
                        $link->{$field} = $link->{$field.'_id'};
                        unset($link->{$field.'_id'});
                    }
                }
                return response()->json($links);
            }
            return response()->json(['message' => 'success'], 201);
        }, 3);
    }

    public function transfer(Request $request, CycleProgress $progress): JsonResponse
    {
        return DB::transaction(function () use ($request, $progress) {
            $group = PlanningGroup::resolve($request, true);
            $source = $group->find($request->route('group'));
            $id = $request->input('new_cycle_id');
            if (!is_string($id) || !Str::isUuid($id)) {
                return response()->json(['error' => 'New Cycle Id is required'], 400);
            }
            $target = $group->find($id);
            if ($source->id === $id || $source->archived_at || $target->archived_at || ($target->end_date && CarbonImmutable::parse($target->end_date)->isPast())) {
                return response()->json(['error' => 'Choose a different, unarchived cycle that has not completed.'], 400);
            }
            $links = $group->rows('cycle_issues')->where('cycle_id', $source->id);
            $ids = WorkItemRead::query($group->access)->whereIn('s.group', ['backlog', 'unstarted', 'started'])
                ->whereIn('i.id', (clone $links)->select('issue_id'))->orderBy('i.id')->pluck('i.id');
            if ($ids->isNotEmpty() || !json_decode($source->progress_snapshot, true)) {
                $snapshot = $progress->snapshot($group, $source);
                $group->rows('cycles')->where('id', $source->id)->update(['progress_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            }
            foreach ($ids as $issue) {
                $this->attach($group, $target, $issue);
            }
            return response()->json(['message' => 'Success']);
        }, 3);
    }

    public function modulesForIssue(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $group = PlanningGroup::resolve($request, true);
            $issue = WorkItemRead::one($group->access, 'id', $request->route('issue'));
            $validator = Validator::make($request->all(), ['modules' => ['array'], 'modules.*' => ['uuid'],
                'removed_modules' => ['array'], 'removed_modules.*' => ['uuid']]);
            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }
            foreach (['modules' => true, 'removed_modules' => false] as $key => $add) {
                $rows = $group->rows('modules')->whereIn('id', $request->input($key, []))->whereNull('archived_at')->get();
                foreach ($rows as $row) {
                    $add ? $this->attach($group, $row, $issue->id) : $this->detach($group, $row, $issue->id);
                }
            }
            return response()->json(['message' => 'success'], 201);
        }, 3);
    }

    private function detach(PlanningGroup $group, object $row, string $id): void
    {
        $links = $group->rows($group->entity.'_issues')->where($group->entity.'_id', $row->id)->where('issue_id', $id);
        if ($relation = (clone $links)->value('id')) {
            $links->update(['deleted_at' => now(), 'updated_at' => now(), 'updated_by_id' => $group->access->actor]);
            self::history($group, $id, $row, null);
            DomainWebhooks::record($group->access, $group->entity.'_issue', $relation, 'deleted');
        }
    }

    private function attach(PlanningGroup $group, object $row, string $id): void
    {
        $table = $group->entity.'_issues';
        $key = $group->entity.'_id';
        $links = $group->rows($table)->where('issue_id', $id);
        if ((clone $links)->where($key, $row->id)->exists()) {
            return;
        }
        $old = null;
        $move = $group->entity === 'cycle' || $group->access->external;
        if ($move && ($previous = (clone $links)->orderBy('created_at')->first())) {
            $old = $group->rows($group->table)->where('id', $previous->{$key})->first();
            $links->where('id', $previous->id)->update([$key => $row->id, 'updated_at' => now(), 'updated_by_id' => $group->access->actor]);
            DomainWebhooks::record($group->access, $group->entity.'_issue', $previous->id, 'updated', [$group->entity => [$previous->{$key}, $row->id]]);
        } else {
            $relation = (string) Str::uuid();
            DB::table($table)->insert($group->stamp() + ['id' => $relation, 'issue_id' => $id, $key => $row->id]);
            DomainWebhooks::record($group->access, $group->entity.'_issue', $relation, 'created');
        }
        self::history($group, $id, $old, $row);
    }

    public static function history(PlanningGroup $group, string $id, ?object $old, ?object $new): void
    {
        $verb = $old ? ($new ? 'updated' : 'deleted') : 'created';
        $comment = match ($verb) {
            'created' => 'added '.$group->entity.' '.$new->name,
            'updated' => 'updated '.$group->entity.' from '.$old->name.' to '.$new->name,
            'deleted' => 'removed this issue from '.$old->name,
        };
        DB::table('issue_activities')->insert($group->stamp() + ['id' => (string) Str::uuid(), 'issue_id' => $id,
            'actor_id' => $group->access->actor, 'field' => $group->table, 'verb' => $verb, 'comment' => $comment, 'attachments' => '{}',
            'old_value' => $old?->name ?? '', 'new_value' => $new?->name ?? '', 'old_identifier' => $old?->id, 'new_identifier' => $new?->id,
            'epoch' => now()->timestamp]);
        $group->rows('issues')->where('id', $id)->update(['updated_at' => now()]);
    }
}
