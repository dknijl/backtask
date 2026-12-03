<?php

namespace App\Personal;

use App\Pages\ProjectPages;
use App\WorkItems\ProjectAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class Favorites
{
    public function index(Request $request): JsonResponse
    {
        $scope = $this->scope($request);
        $rows = $scope->own('user_favorites', 'user_id');
        $parent = $request->route('favorite');
        if ($parent) {
            (clone $rows)->where('id', $parent)->where('is_folder', true)->firstOrFail();
        }
        $favorites = $rows->where('parent_id', $parent)->orderBy('sequence')->orderBy('id')->get();
        $projects = $scope->projects()->select('p.*', 'pm.role')->get()->keyBy('id');
        $entities = [];
        foreach ($favorites->where('is_folder', false)->groupBy(fn ($row) => $row->entity_type.':'.$row->project_id) as $key => $group) {
            $first = $group->first();
            $query = $this->entities($scope, $first->entity_type, $first->project_id, $projects->get($first->project_id));
            if ($query) {
                $entities[$key] = DB::query()->fromSub($query, 'entity')->whereIn('id', $group->pluck('entity_identifier'))->get()->keyBy('id');
            }
        }
        $result = [];
        foreach ($favorites as $row) {
            $data = ($entities[$row->entity_type.':'.$row->project_id] ?? null)?->get($row->entity_identifier);
            if ($row->is_folder || $data) {
                $result[] = $this->resource($row, $data);
            }
        }
        return response()->json($result);
    }

    public function legacyProject(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $scope = $this->scope($request,true);
            if ($request->isMethod('DELETE')) {
                $id = $request->route('project');
                $query = $scope->own('user_favorites','user_id')->where('entity_type','project')->where('entity_identifier',$id)->where('project_id',$id);
                abort_unless($query->delete(),404);
            } else {
                $id = $request->validate(['project'=>'required|uuid'])['project'];
                $request->replace(['entity_type'=>'project','entity_identifier'=>$id,'project_id'=>$id]);
                $this->write($request);
            }
            return response()->noContent();
        },3);
    }

    public function write(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $scope = $this->scope($request, true);
            $rows = $scope->own('user_favorites', 'user_id');
            $id = $request->route('favorite');
            $row = $id ? (clone $rows)->where('id', $id)->lockForUpdate()->firstOrFail() : null;
            if ($request->isMethod('DELETE')) {
                if ($row->is_folder) {
                    (clone $rows)->where('parent_id', $id)->delete();
                }
                (clone $rows)->where('id', $id)->delete();
                return response()->noContent();
            }
            $rules = ['name' => 'nullable|string|max:255', 'sequence' => 'sometimes|numeric', 'parent' => 'nullable|uuid'];
            if (!$row) {
                $rules += ['entity_type' => 'required|in:folder,issue,project,cycle,module,view,page', 'entity_identifier' => 'nullable|uuid',
                    'is_folder' => 'sometimes|boolean', 'project_id' => 'nullable|uuid'];
            }
            $v = Validator::make($request->all(), $rules);
            if ($v->fails()) {
                ProjectAccess::reject($v->errors()->toArray(), 400);
            }
            $data = $v->validated();
            $type = $row->entity_type ?? $data['entity_type'];
            $folder = $type === 'folder';
            if (isset($data['parent'])) {
                abort_if($folder, 400);
                (clone $rows)->where('id', $data['parent'])->where('is_folder', true)->firstOrFail();
            }
            $meta = null;
            if (!$folder) {
                $entityId = $row ? $row->entity_identifier : ($data['entity_identifier'] ?? null);
                $projectId = $row ? $row->project_id : ($data['project_id'] ?? null);
                abort_unless($entityId && ($projectId || $type === 'view'), 400);
                $project = $projectId ? $scope->projects()->where('p.id', $projectId)->select('p.*','pm.role')->first() : null;
                $query = $this->entities($scope, $type, $projectId, $project);
                abort_unless($query, 404);
                $meta = DB::query()->fromSub($query, 'entity')->where('id', $entityId)->firstOrFail();
                if (!$id && $existing = (clone $rows)->where('entity_type', $type)->where('entity_identifier', $entityId)->first()) {
                    return response()->json($this->resource($existing, $meta));
                }
            } elseif ((!$row || array_key_exists('name', $data)) && trim($data['name'] ?? '') === '') {
                abort(400, 'A folder name is required.');
            }
            if (array_key_exists('parent', $data)) {
                $data['parent_id'] = $data['parent'];
                unset($data['parent']);
            }
            $stamp = ['updated_at' => now(), 'updated_by_id' => $scope->actor];
            if ($id) {
                (clone $rows)->where('id', $id)->update($data + $stamp);
            } else {
                $id = (string) Str::uuid();
                $data['is_folder'] = $folder;
                if ($folder) {
                    $data['entity_identifier'] = $data['project_id'] = null;
                }
                $last = (clone $rows)->max('sequence');
                DB::table('user_favorites')->insert($data + $stamp + ['id' => $id, 'user_id' => $scope->actor,
                    'workspace_id' => $scope->workspace->id, 'sequence' => $last === null ? 65535 : $last + 10000,
                    'created_at' => now(), 'created_by_id' => $scope->actor]);
            }
            return response()->json($this->resource((clone $rows)->where('id', $id)->firstOrFail(), $meta));
        }, 3);
    }

    private function scope(Request $request, bool $lock = false): WorkspaceData
    {
        $scope = WorkspaceData::current($request, $lock);
        abort_if($scope->workspace->role < 15, 403);
        return $scope;
    }

    private function entities(WorkspaceData $scope, string $type, ?string $projectId, ?object $project): ?Builder
    {
        if ($projectId && !$project) {
            return null;
        }
        if ($type === 'view') {
            $query = DB::table('issue_views')->where('workspace_id', $scope->workspace->id)->where('project_id', $projectId)->whereNull('deleted_at');
            return $query->where(fn ($q) => $q->where('owned_by_id', $scope->actor)
                ->when(!$project || $project->role > 5 || $project->guest_view_all_features, fn ($v) => $v->orWhere('access', 1)))
                ->select('id', 'name', 'logo_props', 'project_id');
        }
        if (!$project) {
            return null;
        }
        if ($type === 'project') {
            return $scope->projects()->where('p.id', $projectId)->select('p.id','p.name','p.logo_props');
        }
        if ($type === 'issue') {
            return $scope->issues()->where('i.project_id', $projectId)->select('i.id', 'i.name', 'i.sequence_id', 'p.identifier');
        }
        if ($type === 'page') {
            $access = new ProjectAccess($project, $scope->actor, false);
            return ProjectPages::visible($access)->whereNull('p.archived_at')->select('p.id', 'p.name', 'p.logo_props','link.project_id');
        }
        if (in_array($type, ['cycle','module'], true) && $project->role >= 15) {
            return DB::table($type.'s')->where('workspace_id', $scope->workspace->id)->where('project_id', $projectId)
                ->whereNull('deleted_at')->whereNull('archived_at')->select('id', 'name', 'logo_props', 'project_id');
        }
        return null;
    }

    private function resource(object $row, ?object $entity): array
    {
        if (isset($entity->logo_props)) {
            $entity->logo_props = json_decode($entity->logo_props);
        }
        return ['id' => $row->id, 'entity_type' => $row->entity_type, 'entity_identifier' => $row->entity_identifier,
            'entity_data' => $row->entity_type === 'issue' ? null : $entity, 'name' => $row->name ?? ($row->entity_type === 'issue' ? $entity?->name : null),
            'is_folder' => (bool) $row->is_folder, 'sequence' => $row->sequence, 'parent' => $row->parent_id,
            'workspace_id' => $row->workspace_id, 'project_id' => $row->project_id];
    }
}
