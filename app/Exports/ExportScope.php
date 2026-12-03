<?php

namespace App\Exports;

use App\WorkItems\WorkItemRead;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final readonly class ExportScope
{
    private function __construct(public string $workspace, public string $slug, public string $actor) {}

    public static function find(string $actor, ?string $slug = null, ?string $id = null): ?self
    {
        $row = DB::table('workspaces as w')->join('workspace_members as wm', 'wm.workspace_id', '=', 'w.id')
            ->join('users as u', 'u.id', '=', 'wm.member_id')->where('u.id', $actor)->where('u.is_active', true)
            ->whereIn('wm.role', [15, 20])->where('wm.is_active', true)->whereNull('wm.deleted_at')->whereNull('w.deleted_at')
            ->when($slug !== null, fn ($q) => $q->where('w.slug', $slug))->when($id !== null, fn ($q) => $q->where('w.id', $id))
            ->first(['w.id', 'w.slug']);
        return $row ? new self($row->id, $row->slug, $actor) : null;
    }

    public function projects(): Builder
    {
        return DB::table('projects as p')->join('project_members as pm', 'pm.project_id', '=', 'p.id')
            ->whereColumn('pm.workspace_id', 'p.workspace_id')->where('p.workspace_id', $this->workspace)
            ->where('pm.member_id', $this->actor)->whereIn('pm.role', [5, 15, 20])->where('pm.is_active', true)
            ->whereNull('pm.deleted_at')->whereNull('p.deleted_at')->whereNull('p.archived_at');
    }

    public function covers(array $projects): bool
    {
        return count($projects) === $this->projects()->whereIn('p.id', $projects)->count();
    }

    public function issues(array $projects): Builder
    {
        $members = $this->projects()->whereIn('p.id', $projects)->select('p.id', 'p.identifier', 'p.name', 'pm.role', 'p.guest_view_all_features');
        return WorkItemRead::inWorkspace($this->workspace)->select('i.id', 'i.project_id')
            ->joinSub($members, 'pr', 'pr.id', '=', 'i.project_id')
            ->where(fn ($q) => $q->where('pr.role', '>', 5)->orWhere('pr.guest_view_all_features', true)->orWhere('i.created_by_id', $this->actor));
    }

    public static function projectIds(object $row): array
    {
        $stored = $row->project ?? '[]';
        // Existing PostgreSQL rows expose uuid[] in its standard array text representation.
        if (str_starts_with($stored, '{')) {
            return trim($stored, '{}') === '' ? [] : explode(',', trim($stored, '{}'));
        }
        return json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
    }
}
