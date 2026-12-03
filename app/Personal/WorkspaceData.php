<?php

namespace App\Personal;

use App\Workspaces\WorkspaceAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class WorkspaceData
{
    public function __construct(public object $workspace, public string $actor) {}

    public static function current(Request $request, bool $lock = false): self
    {
        $scope = WorkspaceAccess::resolve($request, $lock);
        return new self($scope->workspace, $scope->user->id);
    }

    public function projects(): Builder
    {
        return DB::table('projects as p')->join('project_members as pm', function ($join) {
            $join->on('pm.project_id', '=', 'p.id')->on('pm.workspace_id', '=', 'p.workspace_id');
        })->where('p.workspace_id', $this->workspace->id)->whereNull('p.deleted_at')->whereNull('p.archived_at')
            ->where('pm.member_id', $this->actor)->whereNull('pm.deleted_at')->where('pm.is_active', true)->whereIn('pm.role', [5, 15, 20]);
    }

    /** Live document routes for this actor; a document may have several eligible projects. */
    public function pages(): Builder
    {
        return $this->projects()->where('p.page_view', true)
            ->join('project_pages as l', fn ($j) => $j->on('l.project_id', '=', 'p.id')->on('l.workspace_id', '=', 'p.workspace_id'))
            ->join('pages as e', fn ($j) => $j->on('e.id', '=', 'l.page_id')->on('e.workspace_id', '=', 'p.workspace_id'))
            ->whereNull('l.deleted_at')->whereNull('e.deleted_at')->whereNull('e.archived_at')
            ->where(fn ($q) => $q->where('e.owned_by_id', $this->actor)->orWhere(fn ($public) =>
                $public->where('e.access', 0)->where(fn ($reader) => $reader->where('p.guest_view_all_features', true)
                    ->when($this->workspace->role >= 15, fn ($q) => $q->orWhere('pm.role', '>=', 15)))));
    }

    public function issues(): Builder
    {
        return $this->projects()->join('issues as i', fn ($j) => $j->on('i.project_id','=','p.id')->on('i.workspace_id','=','p.workspace_id'))
            ->leftJoin('states as s', fn ($j) => $j->on('s.id','=','i.state_id')->on('s.project_id','=','i.project_id'))
            ->whereNull('i.deleted_at')->whereNull('i.archived_at')->where('i.is_draft', false)
            ->where(fn ($q) => $q->whereNull('s.id')->orWhere('s.group','!=','triage'))
            ->where(fn ($q) => $q->where('i.created_by_id',$this->actor)->orWhere('p.guest_view_all_features',true)
                ->when($this->workspace->role >= 15, fn ($q) => $q->orWhere('pm.role','>=',15)));
    }

    public function own(string $table, string $actorColumn): Builder
    {
        return DB::table($table)->where('workspace_id', $this->workspace->id)->where($actorColumn, $this->actor)->whereNull('deleted_at');
    }

    public function projectRows(string $table): Builder
    {
        return DB::table($table)->where('workspace_id', $this->workspace->id)->whereNull('deleted_at')->whereIn('project_id', $this->projects()->select('p.id'));
    }

    public static function resource(object $row, array $json, array $relations): array
    {
        $values = (array) $row;
        foreach ($json as $field) {
            if (isset($values[$field])) {
                $values[$field] = json_decode($values[$field], flags: JSON_THROW_ON_ERROR);
            }
        }
        foreach ($relations as $field) {
            if (array_key_exists($field.'_id', $values)) {
                $values[$field] = $values[$field.'_id'];
                unset($values[$field.'_id']);
            }
        }
        return $values;
    }
}
