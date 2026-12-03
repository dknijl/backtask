<?php

namespace App\Planning;

use App\WorkItems\ProjectAccess;
use App\Webhooks\DomainWebhooks;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class PlanningController
{
    public function read(Request $request): JsonResponse
    {
        $id = $request->route('group');
        $archived = $request->routeIs('planning.archived.*', 'external.planning.archived.*');
        $group = PlanningGroup::resolve($request, allowGuest: !$id && !$archived);
        if ($group->access->external && !$id) {
            $size = filter_var($request->query('per_page', 1000), FILTER_VALIDATE_INT);
            $cursor = $request->query('cursor', "$size:0:0");
            if (!$size || $size < 1 || $size > 1000 || !is_string($cursor) || !preg_match('/^(\d{1,4}):(\d{1,9}):[01]$/D', $cursor, $parts)) {
                ProjectAccess::reject(['detail' => 'Invalid pagination parameter.'], 400);
            }
            $page = (int) $parts[2];
            $countQuery = $group->rows($group->table);
            $total = ($archived ? $countQuery->whereNotNull('archived_at') : $countQuery->whereNull('archived_at'))->count();
            $order = $request->query('order_by', '-created_at');
            $results = $group->list($archived, limit: $size, offset: $page * $size, order: is_string($order) ? $order : '');
            return response()->json(['grouped_by' => null, 'sub_grouped_by' => null, 'count' => count($results), 'total_count' => $total,
                'total_results' => $total, 'total_pages' => (int) ceil($total / $size), 'extra_stats' => null, 'results' => $results,
                'next_cursor' => $size.':'.($page + 1).':0', 'prev_cursor' => $size.':'.($page - 1).':1',
                'next_page_results' => ($page + 1) * $size < $total, 'prev_page_results' => $page > 0]);
        }
        $rows = $group->list($archived, $id, $request->query('cycle_view') === 'current');
        abort_if($id && !$rows, 404);
        return response()->json($id ? $rows[0] : $rows);
    }

    public function write(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $group = PlanningGroup::resolve($request, true);
            $id = $request->route('group');
            $current = $id ? $group->find($id) : null;
            if ($request->isMethod('DELETE')) {
                if ($group->access->project->role < 20 && $current->created_by_id !== $group->access->actor) {
                    ProjectAccess::denied();
                }
                return $this->remove($group, $current);
            }
            if ($current?->archived_at) {
                return response()->json(['error' => 'Archived '.$group->entity.' cannot be updated'], 400);
            }
            $cycle = $group->entity === 'cycle';
            $end = $cycle ? 'end_date' : 'target_date';
            $rules = ['name' => [$id && $request->isMethod('PATCH') ? 'sometimes' : 'required', 'string', 'max:255'],
                'description' => ['nullable', 'string'], 'start_date' => ['nullable', 'date'], $end => ['nullable', 'date'],
                'external_id' => ['nullable', 'string', 'max:255'], 'external_source' => ['nullable', 'string', 'max:255'],
                'logo_props' => ['array'], 'view_props' => ['array'], 'sort_order' => ['numeric']];
            $rules += $cycle ? ['timezone' => ['timezone:all']] : ['status' => ['in:backlog,planned,in-progress,paused,completed,cancelled'],
                'member_ids' => ['array'], 'member_ids.*' => ['uuid', 'distinct'], 'lead_id' => ['nullable', 'uuid'],
                'description_html' => ['nullable'], 'description_text' => ['nullable']];
            if ($group->access->external && !DB::table('projects')->where('id', $group->access->project->id)->value($group->entity.'_view')) {
                return response()->json(['non_field_errors' => [ucfirst($group->table).' are not enabled for this project']], 400);
            }
            $input = $request->all();
            if ($group->access->external) {
                if ($cycle && array_key_exists('owned_by', $input)) {
                    $rules['owned_by_id'] = ['nullable', 'uuid'];
                    $input['owned_by_id'] = $input['owned_by'];
                }
                if (!$cycle && array_key_exists('lead', $input)) {
                    $input['lead_id'] = $input['lead'];
                }
                if (!$cycle && array_key_exists('members', $input)) {
                    $input['member_ids'] = $input['members'];
                }
            }
            $validator = Validator::make($input, $rules);
            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }
            $values = $validator->validated();
            if ($cycle && $current?->end_date && CarbonImmutable::parse($current->end_date)->isPast()) {
                if (!array_key_exists('sort_order', $values)) {
                    return response()->json(['error' => 'The Cycle has already been completed so it cannot be edited'], 400);
                }
                $values = ['sort_order' => $values['sort_order']];
            }
            if ($cycle) {
                foreach (['start_date', $end] as $date) {
                    if (isset($values[$date])) {
                        $values[$date] = $group->day($values[$date], $date === 'start_date')->toIso8601String();
                    }
                }
            }
            $startDate = array_key_exists('start_date', $values) ? $values['start_date'] : $current?->start_date;
            $endDate = array_key_exists($end, $values) ? $values[$end] : $current?->{$end};
            if ($cycle && (($startDate === null) !== ($endDate === null))) {
                return response()->json(['error' => 'Both start date and end date are either required or are to be null'], 400);
            }
            if ($startDate && $endDate && CarbonImmutable::parse($startDate)->gt(CarbonImmutable::parse($endDate))) {
                return response()->json(['non_field_errors' => ['Start date cannot exceed '.($cycle ? 'end date' : 'target date')]], 400);
            }
            if ($cycle && array_key_exists('owned_by_id', $values) && !$values['owned_by_id']) {
                $values['owned_by_id'] = $current?->owned_by_id ?? $group->access->actor;
            }
            $members = $values['member_ids'] ?? null;
            unset($values['member_ids']);
            $people = array_values(array_unique(array_filter([...($members ?? []), $values['lead_id'] ?? null, $values['owned_by_id'] ?? null])));
            if ($people && $group->rows('project_members')->where('is_active', true)->whereIn('member_id', $people)->count() !== count($people)) {
                return response()->json(['error' => 'The lead and members must belong to this project.'], 400);
            }
            $rows = $group->rows($group->table);
            if (!$cycle && isset($values['name']) && (clone $rows)->where('name', $values['name'])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists()) {
                return response()->json(['error' => 'Module with this name already exists'], 400);
            }
            $json = $request->isJson() ? json_decode($request->getContent()) : null;
            foreach (['logo_props', 'view_props', 'description_html', 'description_text'] as $field) {
                if (isset($values[$field])) {
                    $values[$field] = json_encode($json->{$field} ?? $values[$field], JSON_THROW_ON_ERROR);
                }
            }
            if (array_key_exists('description', $values)) {
                $values['description'] ??= '';
            }
            if ($current) {
                (clone $rows)->where('id', $id)->update($values + ['updated_at' => now(), 'updated_by_id' => $group->access->actor]);
            } else {
                $min = (clone $rows)->min('sort_order');
                $id = (string) Str::uuid();
                $values['sort_order'] = $min === null ? ($values['sort_order'] ?? 65535) : $min - 10000;
                $rows->insert($values + $group->stamp() + ['id' => $id, 'description' => '', 'view_props' => '{}', 'logo_props' => '{}'] +
                    ($cycle ? ['owned_by_id' => $group->access->actor, 'timezone' => 'UTC', 'version' => 1, 'progress_snapshot' => '{}'] : ['status' => 'planned']));
            }
            if ($members !== null) {
                $existing = $group->rows('module_members')->where('module_id', $id);
                $kept = (clone $existing)->pluck('member_id')->all();
                (clone $existing)->whereNotIn('member_id', $members)->update(['deleted_at' => now(), 'updated_at' => now()]);
                foreach (array_diff($members, $kept) as $member) {
                    DB::table('module_members')->insert($group->stamp() + ['id' => (string) Str::uuid(), 'module_id' => $id, 'member_id' => $member]);
                }
            }
            $changes = [];
            if ($current) {
                foreach ($values as $field => $value) {
                    $before = $current->{$field};
                    if (in_array($field, ['logo_props', 'view_props', 'description_html', 'description_text'], true)) {
                        $before = $before === null ? null : json_decode($before, true);
                        $value = $value === null ? null : json_decode($value, true);
                    }
                    $changes[$field] = [$before, $value];
                }
                if ($members !== null) {
                    sort($kept);
                    sort($members);
                    $changes['members'] = [$kept, $members];
                }
            }
            DomainWebhooks::record($group->access, $group->entity, $id, $current ? 'updated' : 'created', $changes);
            return response()->json($group->list(false, $id)[0], $current ? 200 : 201);
        }, 3);
    }

    public function archive(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $group = PlanningGroup::resolve($request, true);
            $row = $group->find($request->route('group'));
            $archive = $request->isMethod('POST');
            if ($archive && $group->entity === 'cycle' && (!$row->end_date || CarbonImmutable::parse($row->end_date)->isFuture())) {
                return response()->json(['error' => 'Only completed cycles can be archived'], 400);
            }
            if ($archive && $group->entity === 'module' && !in_array($row->status, ['completed', 'cancelled'], true)) {
                return response()->json(['error' => 'Only completed or cancelled modules can be archived'], 400);
            }
            $stamp = $archive ? now() : null;
            $group->rows($group->table)->where('id', $row->id)->update(['archived_at' => $stamp, 'updated_at' => now()]);
            if ($archive) {
                $group->rows('user_favorites')->where('entity_type', $group->entity)->where('entity_identifier', $row->id)
                    ->update(['deleted_at' => now()]);
                return response()->json(['archived_at' => $stamp]);
            }
            return response()->noContent();
        });
    }

    private function remove(PlanningGroup $group, object $row): Response
    {
        $relations = $group->rows($group->entity.'_issues')->where($group->entity.'_id', $row->id);
        foreach ((clone $relations)->pluck('issue_id') as $issue) {
            PlanningIssues::history($group, $issue, $row, null);
        }
        $changes = ['deleted_at' => now(), 'updated_at' => now(), 'updated_by_id' => $group->access->actor];
        foreach ((clone $relations)->pluck('id') as $relation) {
            DomainWebhooks::record($group->access, $group->entity.'_issue', $relation, 'deleted');
        }
        $relations->update($changes);
        $group->rows($group->entity.'_user_properties')->where($group->entity.'_id', $row->id)->update($changes);
        if ($group->entity === 'module') {
            foreach (['module_members', 'module_links'] as $table) {
                $group->rows($table)->where('module_id', $row->id)->update($changes);
            }
        }
        $group->rows('user_favorites')->where('entity_type', $group->entity)->where('entity_identifier', $row->id)->update($changes);
        $group->rows('user_recent_visits')->where('entity_name', $group->entity)->where('entity_identifier', $row->id)->update($changes);
        $group->rows($group->table)->where('id', $row->id)->update($changes);
        DomainWebhooks::record($group->access, $group->entity, $row->id, 'deleted');
        return response()->noContent();
    }
}
