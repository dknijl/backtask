<?php

namespace App\Workspaces;

use App\WorkItems\ProjectAccess;
use App\WorkItems\ProjectCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ExternalProjectDirectory
{
    private const LITE = ['id', 'identifier', 'name', 'cover_image', 'icon_prop', 'emoji', 'description', 'cover_image_url', 'archived_at'];

    public function __construct(private readonly WorkspaceAccess $scope) {}

    private function visible(): Builder
    {
        $q = Projects::visibleTo($this->scope->workspace, $this->scope->user);
        if ((int) $this->scope->workspace->role === 20) {
            $q->where(fn ($visible) => $visible->whereNotNull('pm.id')->orWhere('p.network', 2));
        }
        return $q;
    }

    private function rows(bool $lite = false): Builder
    {
        $q = $this->visible()->addSelect('pm.sort_order');
        if (!$lite) {
            $counts = ['total_cycles' => 'cycles', 'total_modules' => 'modules', 'total_members' => 'project_members', 'is_deployed' => 'deploy_boards'];
            foreach ($counts as $field => $table) {
                $sub = DB::table($table.' as c')->whereColumn('c.workspace_id', 'p.workspace_id')->whereColumn('c.project_id', 'p.id')->whereNull('c.deleted_at');
                if ($table === 'project_members') {
                    $sub->join('workspace_members as wm', fn ($join) => $join->on('wm.workspace_id', '=', 'c.workspace_id')->on('wm.member_id', '=', 'c.member_id'))
                        ->join('users as u', 'u.id', '=', 'c.member_id')->where('u.is_active', true)->where('u.is_bot', false)
                        ->whereNull('wm.deleted_at')->where('wm.is_active', true)->where('c.is_active', true);
                }
                $q->selectSub($sub->selectRaw('count(*)'), $field);
            }
        }
        return $q;
    }

    public function listing(Request $request, bool $lite): JsonResponse
    {
        $rows = $this->rows($lite);
        if ($lite && !$request->boolean('include_archived')) {
            $rows->whereNull('p.archived_at');
        }
        $default = $lite ? '-created_at' : 'sort_order';
        $order = $request->query('order_by', $default);
        if (!is_string($order) || !in_array(ltrim($order, '-'), ['created_at', 'updated_at', 'name', 'network', 'sort_order'], true)) {
            $order = $default;
        }
        $column = ltrim($order, '-');
        $direction = str_starts_with($order, '-') ? 'desc' : 'asc';
        if ($column === 'sort_order') {
            $rows->orderByRaw($direction === 'asc' ? 'pm.sort_order asc nulls last' : 'pm.sort_order desc nulls first');
        } else {
            $rows->orderBy('p.'.$column, $direction);
        }
        $rows->orderBy('p.id');
        return ProjectCollection::page($request, $rows, fn ($row) => $this->render($row, $lite, $request));
    }

    public function one(string $id, ?Request $request = null): object
    {
        return $this->render($this->rows()->where('p.id', $id)->firstOrFail(), false, $request);
    }

    private function render(object $row, bool $lite, ?Request $request): object
    {
        $data = Projects::serialized($row);
        if ($lite) {
            return (object) array_intersect_key($data, array_flip(self::LITE));
        }
        $data['is_member'] = $data['member_role'] !== null;
        $data['is_deployed'] = (bool) $data['is_deployed'];
        if ($data['is_member'] && (int) $this->scope->workspace->role === 5) {
            $data['member_role'] = 5;
        }
        if (!$request) {
            return (object) $data;
        }
        $fields = $request->query('fields', '');
        $expand = $request->query('expand', '');
        if (!is_string($fields) || !is_string($expand)) {
            ProjectAccess::reject(['detail' => 'Invalid fields or expand parameter.'], 400);
        }
        if ($fields !== '') {
            $data = array_intersect_key($data, array_flip(explode(',', $fields)));
        }
        foreach (array_intersect(explode(',', $expand), array_keys($data)) as $field) {
            if ($field === 'workspace') {
                $data[$field] = array_intersect_key((array) $this->scope->workspace, array_flip(['id', 'slug', 'name']));
            } elseif ($data[$field] !== null && in_array($field, ['default_assignee', 'project_lead', 'created_by', 'updated_by'], true)) {
                $user = Workspaces::members($row->workspace_id)->join('users as u', 'u.id', '=', 'member_id')->where('u.id', $data[$field])
                    ->where('u.is_active', true)->first(['u.id', 'u.first_name', 'u.last_name', 'u.display_name', 'u.email', 'u.avatar', 'u.avatar_asset_id']);
                $data[$field] = $user ? ExternalMember::user($user, min($row->member_role ?? 15, $this->scope->workspace->role) > 5) : null;
            }
        }
        return (object) $data;
    }
}
