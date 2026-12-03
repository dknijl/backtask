<?php

namespace App\WorkItems;

use App\Workspaces\MembershipDefaults;
use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class IssueDisplayPreferences
{
    public function preferences(Request $request): JsonResponse
    {
        return DB::transaction(static function () use ($request) {
            $access = ProjectAccess::resolve($request, true);
            $identity = ['project_id' => $access->project->id, 'workspace_id' => $access->project->workspace_id, 'user_id' => $access->actor];
            $query = DB::table('project_user_properties')->where($identity)->whereNull('deleted_at');
            $row = (clone $query)->lockForUpdate()->first();
            $json = ['filters', 'display_filters', 'display_properties', 'rich_filters', 'preferences'];
            if (!$row) {
                $values = MembershipDefaults::properties() + ['rich_filters' => (object) []];
                $query->insert($identity + ['id' => (string) Str::uuid(), 'sort_order' => 65535,
                    'created_at' => now(), 'updated_at' => now(), 'created_by_id' => $access->actor, 'preferences' => MembershipDefaults::projectPreferences()]
                    + array_map(fn ($value) => json_encode($value, JSON_THROW_ON_ERROR), $values));
            }
            if ($request->isMethod('PATCH')) {
                $rules = array_fill_keys($json, ['sometimes', 'array']) + ['sort_order' => ['sometimes', 'numeric']];
                $input = $request->except('csrfmiddlewaretoken', '_token');
                $validator = Validator::make($input, $rules);
                if ($validator->fails() || array_diff_key($input, $rules)) {
                    ProjectAccess::reject(['error' => 'Invalid project view preferences.'], 400);
                }
                foreach ($json as $key) {
                    if (array_key_exists($key, $input)) {
                        $input[$key] = json_encode((object) $input[$key], JSON_THROW_ON_ERROR);
                    }
                }
                $query->update($input + ['updated_at' => now(), 'updated_by_id' => $access->actor]);
            }
            $result = (array) $query->firstOrFail();
            foreach ($json as $key) {
                $result[$key] = json_decode($result[$key]);
            }
            foreach (['workspace', 'project', 'user', 'created_by', 'updated_by'] as $key) {
                $result[$key] = $result[$key.'_id'];
                unset($result[$key.'_id']);
            }
            return response()->json($result);
        }, 3);
    }

    public function membership(Request $request): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $record = DB::table('project_members')->where('project_id', $access->project->id)->where('workspace_id', $access->project->workspace_id)
            ->where('member_id', $access->actor)->whereNull('deleted_at')->where('is_active', true)->firstOrFail();
        $member = DB::table('users')->where('id', $access->actor)->first(['id', 'first_name', 'last_name', 'display_name', 'avatar', 'avatar_asset_id', 'is_bot']);
        $member->avatar_url = $member->avatar_asset_id ? '/api/assets/v2/static/'.$member->avatar_asset_id.'/' : $member->avatar;
        unset($member->avatar_asset_id);
        $project = Projects::serialized(DB::table('projects')->where('id', $access->project->id)->first());
        $workspace = Workspaces::resource(DB::table('workspaces')->where('id', $access->project->workspace_id)->first());
        $data = (array) $record;
        foreach (['view_props', 'default_props', 'preferences'] as $key) {
            $data[$key] = json_decode($data[$key]);
        }
        foreach (['created_by', 'updated_by'] as $key) {
            $data[$key] = $data[$key.'_id'];
            unset($data[$key.'_id']);
        }
        unset($data['member_id'], $data['workspace_id'], $data['project_id']);
        $data['role'] = $access->project->role;
        $data['is_active'] = (bool) $data['is_active'];
        return response()->json($data + ['member' => $member, 'project' => array_intersect_key($project, array_flip(['id','name','identifier','description','logo_props','cover_image','cover_image_url'])),
            'workspace' => array_intersect_key($workspace, array_flip(['id','slug','name','logo_url']))]);
    }
}
