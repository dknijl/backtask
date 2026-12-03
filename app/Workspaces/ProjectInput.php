<?php

namespace App\Workspaces;

use App\WorkItems\ProjectAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ProjectInput
{
    public const FLAGS = ['module_view', 'cycle_view', 'issue_views_view', 'page_view', 'intake_view', 'guest_view_all_features',
        'is_time_tracking_enabled', 'is_issue_type_enabled', 'issue_list_panel_enabled'];

    /** Validated project columns, ready to insert or update while holding the workspace lock. */
    public static function columns(Request $request, string $workspace, ?string $project = null): array
    {
        $presence = $project ? 'sometimes|required' : 'required';
        $rules = ['name' => $presence.'|string|max:255', 'identifier' => $presence.'|string|max:12',
            'description' => 'nullable|string', 'network' => 'sometimes|integer|in:0,2', 'timezone' => 'sometimes|timezone:all',
            'project_lead' => 'nullable|uuid', 'default_assignee' => 'nullable|uuid',
            'logo_props' => 'nullable|array', 'icon_prop' => 'nullable|array', 'emoji' => 'nullable|string|max:255',
            'cover_image' => 'nullable|string', 'external_id' => 'nullable|string|max:255', 'external_source' => 'nullable|string|max:255',
            'archive_in' => 'sometimes|integer|between:0,12', 'close_in' => 'sometimes|integer|between:0,12'];
        if ($project) {
            $rules += ['default_state' => 'nullable|uuid', 'estimate' => 'nullable|uuid'];
        }
        $validator = Validator::make($request->all(), $rules + array_fill_keys(self::FLAGS, 'boolean'));
        if ($validator->fails()) {
            ProjectAccess::reject($validator->errors()->toArray(), 400);
        }
        if ($project && array_diff(array_keys($request->except('csrfmiddlewaretoken')), array_keys($rules), self::FLAGS, ['fields', 'expand'])) {
            ProjectAccess::reject(['error' => 'Invalid project settings.'], 400);
        }
        $data = $validator->validated();
        if (isset($data['identifier'])) {
            $data['identifier'] = mb_strtoupper(trim($data['identifier']));
        }
        foreach (['name', 'identifier'] as $field) {
            if (!isset($data[$field])) {
                continue;
            }
            if (trim($data[$field]) === '' || strpbrk($data[$field], '&+,:;$^}{*=?@#|\'<>.()%!-') !== false) {
                ProjectAccess::reject([$field => ['PROJECT_'.strtoupper($field).'_CANNOT_CONTAIN_SPECIAL_CHARACTERS']], 400);
            }
            $duplicate = DB::table('projects')->where('workspace_id', $workspace)->whereNull('deleted_at')
                ->when($project, fn ($q) => $q->where('id', '!=', $project))->where($field, $data[$field])->exists();
            if ($field === 'identifier' && !$duplicate) {
                $duplicate = DB::table('project_identifiers')->where('workspace_id', $workspace)->whereNull('deleted_at')
                    ->when($project, fn ($q) => $q->where('project_id', '!=', $project))->where('name', $data[$field])->exists();
            }
            if ($duplicate) {
                ProjectAccess::reject([$field => ['PROJECT_'.strtoupper($field).'_ALREADY_EXIST']], 400);
            }
        }
        foreach (['project_lead', 'default_assignee'] as $field) {
            if (isset($data[$field]) && !Workspaces::members($workspace)->join('users as u', 'u.id', '=', 'member_id')
                ->where('u.is_active', true)->where('u.is_bot', false)->where('member_id', $data[$field])
                ->when($field === 'project_lead', fn ($q) => $q->where('role', '>=', 15))->sharedLock()->first()) {
                ProjectAccess::reject([$field => ['The provided user is not a member of this workspace.']], 400);
            }
        }
        foreach (['default_state' => 'states', 'estimate' => 'estimates'] as $field => $table) {
            if (isset($data[$field]) && !DB::table($table)->where('workspace_id', $workspace)->where('project_id', $project)
                ->where('id', $data[$field])->whereNull('deleted_at')->when($field === 'default_state', fn ($q) => $q->where('group', '!=', 'triage'))->exists()) {
                ProjectAccess::reject([$field => ['The selected value must belong to the project.']], 400);
            }
        }
        foreach (['project_lead', 'default_assignee', 'default_state', 'estimate'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field.'_id'] = $data[$field];
                unset($data[$field]);
            }
        }
        foreach (['logo_props', 'icon_prop'] as $field) {
            if (array_key_exists($field, $data) && ($field === 'logo_props' || $data[$field] !== null)) {
                $data[$field] = json_encode((object) $data[$field], JSON_THROW_ON_ERROR);
            }
        }
        if (array_key_exists('description', $data)) {
            $data['description'] ??= '';
        }
        return $data;
    }
}
