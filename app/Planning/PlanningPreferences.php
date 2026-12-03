<?php

namespace App\Planning;

use App\Auth\MemberSession;
use App\WorkItems\ProjectAccess;
use App\Workspaces\MembershipDefaults;
use App\Workspaces\Workspaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class PlanningPreferences
{
    public function workspace(Request $request, MemberSession $session): JsonResponse
    {
        $user = $session->user();
        abort_unless($user, 401);
        $workspace = Workspaces::visibleTo($user)->where('w.slug', $request->route('slug'))->first();
        abort_unless($workspace, 403);
        $kind = $request->route('kind');
        $entity = match ($kind) { 'cycles' => 'cycle', 'modules' => 'module' };
        $projects = DB::table('project_members as pm')->join('projects as p', 'p.id', '=', 'pm.project_id')
            ->whereNull('p.deleted_at')->whereNull('p.archived_at')->whereNull('pm.deleted_at')->where('pm.is_active', true)
            ->whereColumn('p.workspace_id', 'pm.workspace_id')->where('p.workspace_id', $workspace->id)->where('pm.member_id', $user->id)->whereIn('pm.role', [5, 15, 20])
            ->select('p.id', 'p.workspace_id', 'p.timezone', 'p.guest_view_all_features', 'pm.role')->get();
        $result = [];
        foreach ($projects as $project) {
            $project->workspace_role = $workspace->role;
            if ((int) $workspace->role === 5) {
                $project->role = 5;
            }
            $group = new PlanningGroup(new ProjectAccess($project, $user->id, false), $kind, $entity, $project->timezone);
            array_push($result, ...$group->list(false));
        }
        usort($result, static fn ($a, $b) => $b['created_at'] <=> $a['created_at']);
        return response()->json($result);
    }

    public function favorite(Request $request): Response|JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $group = PlanningGroup::resolve($request, true);
            $favorites = $group->rows('user_favorites')->where('entity_type', $group->entity)->where('user_id', $group->access->actor);
            if ($request->isMethod('GET')) {
                return response()->json($favorites->whereIn('entity_identifier', $group->rows($group->table)->whereNull('archived_at')->select('id'))
                    ->orderBy('sequence')->get());
            }
            $id = $request->route('group') ?? $request->input($group->entity);
            abort_unless(is_string($id) && Str::isUuid($id), 400);
            $target = $group->find($id);
            abort_if($target->archived_at, 404);
            $row = $favorites->where('entity_identifier', $id);
            if ($request->isMethod('DELETE')) {
                $row->update(['deleted_at' => now(), 'updated_at' => now()]);
            } elseif (!$row->exists()) {
                $sequence = DB::table('user_favorites')->where('workspace_id', $group->access->project->workspace_id)->whereNull('deleted_at')->max('sequence');
                DB::table('user_favorites')->insert($group->stamp() + ['entity_type' => $group->entity, 'user_id' => $group->access->actor,
                    'id' => (string) Str::uuid(), 'entity_identifier' => $id, 'is_folder' => false,
                    'sequence' => $sequence === null ? 65535 : $sequence + 10000]);
            }
            return response()->noContent();
        });
    }

    public function properties(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $group = PlanningGroup::resolve($request, true, true);
            $row = $group->find($request->route('group'));
            $table = $group->entity.'_user_properties';
            $key = $group->entity.'_id';
            $properties = $group->rows($table)->where($key, $row->id)->where('user_id', $group->access->actor);
            $defaults = MembershipDefaults::properties() + ['rich_filters' => (object) []];
            if (!(clone $properties)->exists()) {
                DB::table($table)->insert($group->stamp() + ['id' => (string) Str::uuid(), $key => $row->id, 'user_id' => $group->access->actor]
                    + array_map(fn ($value) => json_encode($value, JSON_THROW_ON_ERROR), $defaults));
            }
            if ($request->isMethod('PATCH')) {
                $validator = Validator::make($request->all(), array_fill_keys(array_keys($defaults), ['array']));
                if ($validator->fails()) {
                    return response()->json($validator->errors(), 400);
                }
                $json = $request->isJson() ? json_decode($request->getContent()) : null;
                $changes = [];
                foreach ($validator->validated() as $field => $value) {
                    $changes[$field] = json_encode($json->{$field} ?? $value, JSON_THROW_ON_ERROR);
                }
                $properties->update($changes + ['updated_at' => now(), 'updated_by_id' => $group->access->actor]);
            }
            $data = $properties->firstOrFail();
            foreach ($defaults as $field => $_) {
                $data->{$field} = json_decode($data->{$field}, flags: JSON_THROW_ON_ERROR);
            }
            foreach (['workspace', 'project', 'created_by', 'updated_by', 'user', $group->entity] as $field) {
                $data->{$field} = $data->{$field.'_id'};
                unset($data->{$field.'_id'});
            }
            return response()->json($data, $request->isMethod('PATCH') ? 201 : 200);
        });
    }

    public function dates(Request $request): JsonResponse
    {
        $group = PlanningGroup::resolve($request);
        $validator = Validator::make($request->all(), ['start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'], 'cycle_id' => ['nullable', 'uuid']]);
        if ($validator->fails()) {
            return response()->json(['error' => 'Start date and end date both are required'], 400);
        }
        $query = $group->rows('cycles')->where('end_date', '>=', $group->day($request->input('start_date'), true))
            ->where('start_date', '<=', $group->day($request->input('end_date'), false));
        if ($id = $request->input('cycle_id')) {
            $query->where('id', '!=', $id);
        }
        return response()->json($query->exists() ? ['status' => false,
            'error' => 'You have a cycle already on the given dates, if you want to create a draft cycle you can do that by removing dates'] : ['status' => true]);
    }
}
