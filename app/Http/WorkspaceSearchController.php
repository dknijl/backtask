<?php

namespace App\Http;

use App\Personal\WorkspaceData;
use App\Workspaces\WorkspaceAccess;
use App\Workspaces\Workspaces;
use App\Workspaces\Projects;
use App\Auth\PlaneUser;
use Illuminate\Support\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WorkspaceSearchController
{
    private const ENTITIES = ['workspace', 'project', 'issue', 'cycle', 'module', 'issue_view', 'page', 'intake', 'file'];

    public function __invoke(Request $request): JsonResponse
    {
        $access = WorkspaceAccess::resolve($request);
        $scope = new WorkspaceData($access->workspace, $access->user->id);
        $input = $request->validate(['search' => 'sometimes|nullable|string|max:255', 'entities' => 'sometimes|nullable|string|max:255',
            'project_id' => 'sometimes|nullable|uuid', 'workspace_search' => 'sometimes|in:true,false,0,1']);
        $query = trim($input['search'] ?? '');
        $entities = empty($input['entities']) ? self::ENTITIES : array_intersect(self::ENTITIES, array_map('trim', explode(',', $input['entities'])));
        $project = $request->boolean('workspace_search') ? null : ($input['project_id'] ?? null);
        $results = [];
        foreach ($entities as $entity) {
            if ($entity === 'file') {
                $results['file'] = \App\AttachmentSearch\VisibleFiles::quickSearch($scope,$query,$project);
                continue;
            }
            if ($entity === 'workspace') {
                $rows = Workspaces::visibleTo($access->user)->select('w.id', 'w.slug', 'w.name')->orderByDesc('w.created_at');
                $results[$entity] = self::matching($rows, $query, ['w.name'])->get();
                continue;
            }
            if ($entity === 'project') {
                $rows = $scope->projects()->select('p.id', 'p.identifier', 'p.name')->orderByDesc('p.created_at');
                $results[$entity] = self::matching($rows, $query, ['p.name', 'p.identifier'])->get()
                    ->each(fn ($row) => $row->workspace__slug = $scope->workspace->slug);
                continue;
            }
            $rows = $this->entity($scope, $entity)->when($project, fn ($q) => $q->where('p.id', $project));
            $alias = $entity === 'issue' ? 'i' : 'e';
            $fields = [$alias.'.name'];
            if ($entity === 'issue' || $entity === 'intake') {
                $fields[] = 'p.identifier';
            }
            $rows->addSelect($alias.'.id', $alias.'.name', 'p.id as project_id', 'p.identifier as project__identifier')
                ->orderByDesc($alias.'.created_at');
            $number = in_array($entity, ['issue', 'intake'], true) ? $alias.'.sequence_id' : null;
            if ($number) {
                $rows->addSelect($number);
            }
            $found = self::matching($rows, $query, $fields, $number)->limit(100)->get()
                ->each(fn ($row) => $row->workspace__slug = $scope->workspace->slug);
            $results[$entity] = $entity === 'page' ? $found->groupBy('id')->map(fn ($links) => [
                'id' => $links[0]->id, 'name' => $links[0]->name, 'workspace__slug' => $scope->workspace->slug,
                'project_ids' => $links->pluck('project_id'), 'project_identifiers' => $links->pluck('project__identifier'),
            ])->values() : $found;
        }
        return response()->json(['results' => (object) $results]);
    }

    public function suggestions(Request $request): JsonResponse
    {
        $access = WorkspaceAccess::resolve($request);
        $scope = new WorkspaceData($access->workspace, $access->user->id);
        $input = $request->validate(['query' => 'sometimes|nullable|string|max:255','query_type' => 'sometimes|string|max:255',
            'project_id' => 'sometimes|nullable|uuid','count' => 'sometimes|integer|min:0']);
        $query = trim($input['query'] ?? '');
        $project = $input['project_id'] ?? null;
        $count = (int) ($input['count'] ?? 5);
        $types = array_intersect(array_map('trim', explode(',', $input['query_type'] ?? 'user_mention')), ['user_mention','project','issue','cycle','module','page']);
        $results = array_fill_keys($types, []);
        if ($project && !$scope->projects()->where('p.id', $project)->exists()) {
            return response()->json((object) $results);
        }
        foreach (array_keys($results) as $type) {
            $results[$type] = match ($type) {
                'user_mention' => $this->mentionPeople($scope, $project, $query, $count),
                'project' => $this->mentionProjects($scope, $access->user, $query, $count),
                default => $this->mentionEntities($scope, $type, $project, $query, $count),
            };
        }
        return response()->json((object) $results);
    }

    private function mentionPeople(WorkspaceData $scope, ?string $project, string $query, int $count): Collection
    {
        $rows = Workspaces::members($scope->workspace->id)->join('users as u','u.id','=','workspace_members.member_id')
            ->where('u.is_active', true)->where('u.is_bot', false)->select('u.id as member__id','u.display_name as member__display_name','u.avatar','u.avatar_asset_id');
        if ($project) {
            $rows->join('project_members as peer', fn ($j) => $j->on('peer.member_id','=','u.id')->on('peer.workspace_id','=','workspace_members.workspace_id'))
                ->where('peer.project_id', $project)->where('peer.is_active', true)->whereNull('peer.deleted_at')->whereIn('peer.role', [5, 15, 20])->orderByDesc('peer.created_at');
        } else {
            $rows->orderByDesc('workspace_members.created_at');
        }
        return self::matching($rows, $query, ['u.first_name','u.last_name','u.display_name'])->orderBy('u.id')->limit($count)->get()
            ->each(function ($row) {
                $row->member__avatar_url = $row->avatar_asset_id ? '/api/assets/v2/static/'.$row->avatar_asset_id.'/' : $row->avatar;
                unset($row->avatar_asset_id, $row->avatar);
            });
    }

    private function mentionProjects(WorkspaceData $scope, PlaneUser $user, string $query, int $count): Collection
    {
        $rows = Projects::visibleTo($scope->workspace, $user)->whereNull('p.archived_at')
            ->where(fn ($q) => $q->whereNotNull('pm.id')->when($scope->workspace->role > 5, fn ($r) => $r->orWhere('p.network', 2)))
            ->select('p.id','p.name','p.identifier','p.logo_props')->orderByDesc('p.created_at');
        return self::matching($rows, $query, ['p.name','p.identifier'])->orderBy('p.id')->limit($count)->get()
            ->each(function ($row) use ($scope) {
                $row->logo_props = json_decode($row->logo_props);
                $row->workspace__slug = $scope->workspace->slug;
            });
    }

    private function mentionEntities(WorkspaceData $scope, string $type, ?string $project, string $query, int $count): Collection
    {
        $rows = $this->entity($scope, $type)->when($project, fn ($q) => $q->where('p.id', $project));
        if ($type === 'issue') {
            return self::matching($rows, $query, ['i.name','p.identifier'], 'i.sequence_id')
                ->select('i.id','i.name','i.sequence_id','i.project_id','i.priority','i.state_id','i.type_id','p.identifier as project__identifier')
                ->orderByDesc('i.created_at')->orderBy('i.id')->limit($count)->get();
        }
        $rows->select('e.id','e.name')->orderByDesc('e.created_at')->orderBy('e.id');
        if ($type === 'page') {
            $rows->addSelect('e.logo_props','p.id as projects__id');
        } else {
            $rows->addSelect('p.id as project_id','p.identifier as project__identifier');
            if ($type === 'cycle') {
                $rows->selectRaw("case when e.start_date <= ? and e.end_date >= ? then 'CURRENT' when e.start_date > ? then 'UPCOMING' when e.end_date < ? then 'COMPLETED' else 'DRAFT' end as status", array_fill(0, 4, now()));
            } else {
                $rows->addSelect('e.status');
            }
        }
        return self::matching($rows, $query, ['e.name'])->limit($count)->get()
            ->each(function ($row) use ($scope, $type) {
                if ($type === 'page') {
                    $row->logo_props = json_decode($row->logo_props);
                }
                $row->workspace__slug = $scope->workspace->slug;
            });
    }

    public function externalIssues(Request $request): JsonResponse
    {
        $scope = WorkspaceData::current($request);
        $input = $request->validate(['search' => 'nullable|string|max:255','project_id' => 'nullable|uuid',
            'workspace_search' => 'sometimes|in:true,false','limit' => 'sometimes|integer|between:1,1000']);
        $query = trim($input['search'] ?? '');
        if ($query === '') {
            return response()->json(['issues' => []]);
        }
        $rows = $scope->issues()->when(isset($input['project_id']) && !$request->boolean('workspace_search'),
            fn ($rows) => $rows->where('p.id', $input['project_id']));
        $results = self::matching($rows, $query, ['i.name','p.identifier'], 'i.sequence_id')
            ->orderByDesc('i.created_at')->orderBy('i.id')->limit((int) ($input['limit'] ?? 10))
            ->get(['i.name','i.id','i.sequence_id','p.identifier as project__identifier','i.project_id']);
        $results->each(fn ($row) => $row->workspace__slug = $scope->workspace->slug);
        return response()->json(['issues' => $results]);
    }

    public function issuePicker(Request $request): JsonResponse
    {
        $scope = WorkspaceData::current($request);
        $project = $request->route('project');
        abort_unless($scope->projects()->where('p.id', $project)->exists(), 403);
        $input = $request->validate(['search' => 'sometimes|nullable|string|max:255','module' => 'sometimes|nullable|uuid',
            'issue_id' => 'sometimes|nullable|uuid','target_date' => 'sometimes|in:none,true,false',
            ...array_fill_keys(['parent','issue_relation','cycle','sub_issue','workspace_search'], 'sometimes|in:true,false,0,1')]);
        $rows = $scope->issues()->when(!$request->boolean('workspace_search'), fn ($q) => $q->where('p.id', $project));
        if (isset($input['issue_id']) && ($request->boolean('parent') || $request->boolean('sub_issue') || $request->boolean('issue_relation'))) {
            // Resolve the anchor in this project even when the selectable issues span the workspace.
            $anchor = $scope->issues()->where('p.id', $project)->where('i.id', $input['issue_id'])->firstOrFail(['i.id','i.parent_id']);
            $rows->where('i.id','!=', $anchor->id);
            if ($request->boolean('parent') || $request->boolean('sub_issue')) {
                if ($anchor->parent_id) {
                    $rows->where('i.id','!=', $anchor->parent_id);
                }
                if ($request->boolean('sub_issue')) {
                    $rows->whereNull('i.parent_id');
                }
                // Traverse the stored hierarchy, including inactive intermediates. UNION terminates
                // even if an adopted project already contains a legacy cycle.
                $walk = $request->boolean('parent') ? 'next.parent_id = relatives.id' : 'next.id = relatives.parent_id';
                $rows->whereRaw("i.id NOT IN (WITH RECURSIVE relatives(id,parent_id) AS (
                    SELECT id,parent_id FROM issues WHERE id = ? AND project_id = ? AND workspace_id = ?
                    UNION SELECT next.id,next.parent_id FROM issues AS next INNER JOIN relatives ON $walk
                    WHERE next.project_id = ? AND next.workspace_id = ?) SELECT id FROM relatives)",
                    [$anchor->id, $project, $scope->workspace->id, $project, $scope->workspace->id]);
            }
            if ($request->boolean('issue_relation')) {
                // An endpoint can be chosen only when the actor can change both sides of the relation.
                $rows->where('pm.role', '>=', 15);
                if ($scope->workspace->role < 15) {
                    $rows->whereRaw('1 = 0');
                }
                $rows->whereNotExists(fn ($q) => $q->selectRaw('1')->from('issue_relations as rel')->whereNull('rel.deleted_at')
                    ->whereColumn('rel.workspace_id','i.workspace_id')
                    ->where(fn ($p) => $p->where('rel.project_id', $project)->orWhereColumn('rel.project_id','i.project_id'))
                    ->where(fn ($r) => $r->where(fn ($side) => $side->where('rel.issue_id', $anchor->id)->whereColumn('rel.related_issue_id','i.id'))
                        ->orWhere(fn ($side) => $side->where('rel.related_issue_id', $anchor->id)->whereColumn('rel.issue_id','i.id'))));
            }
        }
        foreach (['cycle' => 'cycle_issues','module' => 'module_issues'] as $filter => $table) {
            if ($filter === 'cycle' ? !$request->boolean('cycle') : empty($input['module'])) {
                continue;
            }
            $rows->whereNotExists(fn ($q) => $q->selectRaw('1')->from($table.' as link')->whereColumn('link.issue_id','i.id')
                ->whereColumn('link.project_id','i.project_id')->whereColumn('link.workspace_id','i.workspace_id')->whereNull('link.deleted_at')
                ->when($filter==='module', fn ($q) => $q->where('link.module_id', $input['module'])));
        }
        if (($input['target_date'] ?? null) === 'none') {
            $rows->whereNull('i.target_date');
        }
        $rows->select('i.id','i.name','i.start_date','i.sequence_id','p.id as project_id','p.name as project__name','p.identifier as project__identifier',
            's.name as state__name','s.group as state__group','s.color as state__color');
        $results = self::matching($rows, trim($input['search'] ?? ''), ['i.name','p.identifier'], 'i.sequence_id')
            ->orderByDesc('i.created_at')->orderBy('i.id')->limit(100)->get()->each(fn ($row) => $row->workspace__slug = $scope->workspace->slug);
        return response()->json($results);
    }

    private static function matching(Builder $rows, string $query, array $fields, ?string $number = null): Builder
    {
        if ($query === '') {
            return $rows;
        }
        $pattern = '%'.strtr(mb_strtolower($query), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        return $rows->where(function (Builder $where) use ($fields, $pattern, $number, $query) {
            foreach ($fields as $field) {
                $where->orWhereRaw("lower($field) like ? escape '!'", [$pattern]);
            }
            if ($number && preg_match_all('/\b\d{1,9}\b/', $query, $matches)) {
                $where->orWhereIn($number, array_map('intval', $matches[0]));
            }
        });
    }

    private function entity(WorkspaceData $scope, string $entity): Builder
    {
        if ($entity === 'issue') {
            return $scope->issues();
        }
        if ($entity === 'page') {
            return $scope->pages();
        }
        $rows = $scope->projects();
        $table = ['cycle' => 'cycles', 'module' => 'modules', 'issue_view' => 'issue_views', 'intake' => 'issues'][$entity];
        $rows->join($table.' as e', fn ($j) => $j->on('e.project_id', '=', 'p.id')->on('e.workspace_id', '=', 'p.workspace_id'))
            ->whereNull('e.deleted_at');
        if ($entity === 'issue_view') {
            return $rows->where('p.issue_views_view', true)->where(fn ($q) => $q->where('e.owned_by_id', $scope->actor)
                ->orWhere(fn ($public) => $this->projectReader($public->where('e.access', 1), $scope)));
        }
        if ($entity === 'intake') {
            return $rows->where('p.intake_view', true)->join('intake_issues as n', fn ($j) => $j->on('n.issue_id', '=', 'e.id')
                ->on('n.workspace_id', '=', 'p.workspace_id')->on('n.project_id', '=', 'p.id'))->whereNull('n.deleted_at')
                ->join('intakes as inbox', fn ($j) => $j->on('inbox.id','=','n.intake_id')->on('inbox.workspace_id','=','p.workspace_id')
                    ->on('inbox.project_id','=','p.id'))->whereNull('inbox.deleted_at')
                ->whereNull('e.archived_at')->where(fn ($q) => $q->where('n.created_by_id', $scope->actor)
                    ->orWhere(fn ($reader) => $this->projectReader($reader, $scope)));
        }
        return $this->projectReader($rows->where('p.'.$entity.'_view', true)->whereNull('e.archived_at'), $scope);
    }

    private function projectReader(Builder $rows, WorkspaceData $scope): Builder
    {
        return $rows->where(fn ($q) => $q->where('p.guest_view_all_features', true)
            ->when($scope->workspace->role >= 15, fn ($query) => $query->orWhere('pm.role', '>=', 15)));
    }
}
