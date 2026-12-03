<?php

namespace App\Personal;

use App\WorkItems\ProjectAccess;
use App\Workspaces\MembershipDefaults;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class WorkspaceBootstrap
{
    public function member(Request $request): JsonResponse
    {
        $scope = WorkspaceData::current($request);
        $row = $scope->own('workspace_members', 'member_id')->where('is_active', true)->firstOrFail();
        $data = WorkspaceData::resource($row, ['issue_props','view_props','default_props','tips','explored_features','getting_started_checklist'],
            ['workspace','member','created_by','updated_by']);
        $data['is_active'] = true;
        $data['draft_issue_count'] = $scope->own('draft_issues', 'created_by_id')->count();
        return response()->json($data);
    }

    public function roles(Request $request): JsonResponse
    {
        $scope = WorkspaceData::current($request);
        $roles = $scope->projects()->pluck('pm.role', 'p.id')->map(fn ($role) => (int) $scope->workspace->role === 5 ? 5 : $role);
        return response()->json((object) $roles->all());
    }

    public function states(Request $request): JsonResponse
    {
        $scope = WorkspaceData::current($request);
        $rows = $scope->projectRows('states')->where('group', '!=', 'triage')->where('is_triage', false)->orderBy('sequence')->orderBy('id')
            ->get(['id','project_id','workspace_id','name','color','group','default','description','sequence']);
        foreach ($rows->groupBy('group') as $group) {
            foreach ($group as $i => $state) {
                $state->default = (bool) $state->default;
                $state->order = ($i + 1) / count($group);
            }
        }
        return response()->json($rows);
    }

    public function preferences(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $scope = WorkspaceData::current($request, true);
            $sidebar = $request->routeIs('personal.sidebar', 'personal.sidebar.write');
            $table = $sidebar ? 'workspace_user_preferences' : 'workspace_user_properties';
            $rows = $scope->own($table, 'user_id');
            $base = ['workspace_id' => $scope->workspace->id, 'user_id' => $scope->actor, 'created_by_id' => $scope->actor,
                'created_at' => now(), 'updated_at' => now()];
            if ($sidebar) {
                $existing = (clone $rows)->pluck('key')->all();
                foreach (['views','active_cycles','analytics','drafts','your_work','archives','stickies'] as $i => $key) {
                    if (!in_array($key, $existing, true)) {
                        DB::table($table)->insert($base + ['id' => (string) Str::uuid(), 'key' => $key, 'sort_order' => 65535 + 10000 * $i,
                            'is_pinned' => in_array($key, ['your_work','drafts','stickies'], true)]);
                    }
                }
                if ($request->isMethod('PATCH')) {
                    $v = Validator::make(['items' => $request->all()], ['items' => 'array|list','items.*.key' => 'required|string',
                        'items.*.is_pinned' => 'boolean','items.*.sort_order' => 'numeric']);
                    if ($v->fails()) {
                        ProjectAccess::reject($v->errors()->toArray(), 400);
                    }
                    foreach ($v->validated()['items'] as $item) {
                        $key = $item['key'];
                        unset($item['key']);
                        (clone $rows)->where('key', $key)->update($item + ['updated_at' => now()]);
                    }
                    return response()->json(['message' => 'Successfully updated']);
                }
                return response()->json((object) $rows->orderBy('sort_order')->get(['key','sort_order','is_pinned'])
                    ->mapWithKeys(fn ($r) => [$r->key => ['sort_order' => $r->sort_order, 'is_pinned' => (bool) $r->is_pinned]])->all());
            }
            $json = ['filters','display_filters','display_properties','rich_filters'];
            if (!$rows->exists()) {
                DB::table($table)->insert($base + ['id' => (string) Str::uuid(), 'rich_filters' => '{}',
                    'navigation_project_limit' => 10,'navigation_control_preference' => 'ACCORDION'] +
                    array_map(fn ($value) => json_encode($value), MembershipDefaults::properties()));
            }
            if ($request->isMethod('PATCH')) {
                $v = Validator::make($request->all(), array_fill_keys($json, 'array') + ['navigation_project_limit' => 'integer|min:1',
                    'navigation_control_preference' => 'in:ACCORDION,TABBED']);
                if ($v->fails()) {
                    ProjectAccess::reject($v->errors()->toArray(), 400);
                }
                $data = $v->validated();
                foreach (array_intersect(array_keys($data), $json) as $field) {
                    $data[$field] = json_encode((object) $data[$field]);
                }
                $rows->update($data + ['updated_at' => now(), 'updated_by_id' => $scope->actor]);
            }
            return response()->json(WorkspaceData::resource($rows->firstOrFail(), $json, ['workspace','user','created_by','updated_by']));
        }, 3);
    }
}
