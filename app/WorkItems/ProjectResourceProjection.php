<?php

namespace App\WorkItems;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Sparse fields and request-local relation expansions for scoped v1 project resources. */
final class ProjectResourceProjection
{
    private array $columns;
    private array $expansions;
    private array $relations = [];

    public function __construct(private readonly ProjectAccess $access, Request $request, private readonly Closure $resource, private readonly ?Closure $parent = null)
    {
        $fields = $request->query('fields', '');
        $expand = $request->query('expand', '');
        if (!is_string($fields) || !is_string($expand)) {
            ProjectAccess::reject(['detail' => 'Invalid fields or expand parameter.'], 400);
        }
        $this->columns = array_flip(array_filter(explode(',', $fields)));
        $this->expansions = array_intersect(array_unique(explode(',', $expand)), ['workspace', 'project', 'created_by', 'updated_by', 'actor', 'parent', 'issue']);
    }

    public function __invoke(object $row): object
    {
        $data = ($this->resource)($row);
        if ($this->columns) {
            $data = array_intersect_key($data, $this->columns);
        }
        foreach ($this->expansions as $relation) {
            if (!isset($data[$relation])) {
                continue;
            }
            $id = $data[$relation];
            $type = in_array($relation, ['created_by', 'updated_by', 'actor'], true) ? 'user' : $relation;
            $key = $type.':'.$id;
            if (!array_key_exists($key, $this->relations)) {
                $this->relations[$key] = $this->relation($type, $id);
            }
            $data[$relation] = $this->relations[$key];
        }
        return (object) $data;
    }

    private function relation(string $type, string $id): ?object
    {
        $scope = $this->access->project;
        if ($type === 'workspace') {
            return DB::table('workspaces')->where('id', $scope->workspace_id)->first(['id', 'name', 'slug']);
        }
        if ($type === 'parent') {
            return $this->parent ? ($this->parent)($id) : null;
        }
        if ($type === 'issue') {
            $issue = WorkItemRead::query($this->access, null)->where('i.id', $id)->first();
            return $issue ? (object) WorkItemRead::resource($issue, true) : null;
        }
        if ($type === 'project') {
            $project = DB::table('projects')->where('id', $scope->id)->where('workspace_id', $scope->workspace_id)->firstOrFail([
                'id', 'name', 'identifier', 'description', 'icon_prop', 'emoji', 'archived_at', 'cover_image', 'cover_image_asset_id',
            ]);
            $project->icon_prop = $project->icon_prop !== null ? json_decode($project->icon_prop) : null;
            $project->cover_image_url = $project->cover_image_asset_id ? '/api/assets/v2/static/'.$project->cover_image_asset_id.'/' : $project->cover_image;
            unset($project->cover_image_asset_id);
            return $project;
        }
        $user = DB::table('users as u')->join('workspace_members as wm', 'wm.member_id', '=', 'u.id')
            ->where('wm.workspace_id', $scope->workspace_id)->where('u.id', $id)
            ->first(['u.id', 'u.first_name', 'u.last_name', 'u.display_name', 'u.email', 'u.avatar', 'u.avatar_asset_id']);
        if ($user) {
            $user->avatar_url = $user->avatar_asset_id ? '/api/assets/v2/static/'.$user->avatar_asset_id.'/' : ($user->avatar ?: null);
            unset($user->avatar_asset_id);
            if ((int) $scope->role === 5) {
                unset($user->email);
            }
        }
        return $user;
    }
}
