<?php

namespace App\Views;

use App\Auth\MemberSession;
use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemRead;
use App\Workspaces\Workspaces;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class ViewScope
{
    private function __construct(public string $workspace, public string $actor, public int $role, public ?ProjectAccess $access) {}

    public static function resolve(Request $request, bool $lock = false): self
    {
        if ($request->route('project')) {
            $access = ProjectAccess::resolve($request, $lock);
            return new self($access->project->workspace_id, $access->actor, (int) $access->project->role, $access);
        }
        return self::workspace($request, $lock);
    }

    public static function projectWorkspace(ProjectAccess $access): self
    {
        return new self($access->project->workspace_id, $access->actor, (int) $access->project->workspace_role, null);
    }

    public static function workspace(Request $request, bool $lock = false): self
    {
        $session = app(MemberSession::class);
        $user = $lock ? $session->lockedUser() : $session->user();
        abort_unless($user, 401);
        $query = Workspaces::visibleTo($user)->where('w.slug', $request->route('slug'));
        $workspace = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($workspace, 403);
        return new self($workspace->id, $user->id, (int) $workspace->role, null);
    }

    public function rows(string $table): Builder
    {
        return DB::table($table)->where('workspace_id', $this->workspace)
            ->where('project_id', $this->access?->project->id)->whereNull('deleted_at');
    }

    public function views(): Builder
    {
        return $this->rows('issue_views')->where(function (Builder $select): void {
            $select->where('owned_by_id', $this->actor);
            if ($this->role > 5 || $this->access?->project->guest_view_all_features) {
                $select->orWhere('access', 1);
            }
        })->select('issue_views.*')->selectSub($this->favorites()->whereColumn('entity_identifier', 'issue_views.id')
            ->selectRaw('count(*)'), 'is_favorite');
    }

    public function favorites(): Builder
    {
        return $this->rows('user_favorites')->where('user_id', $this->actor)->where('entity_type', 'view');
    }

    public function issues(): Builder
    {
        if ($this->access) {
            return WorkItemRead::query($this->access);
        }
        $issues = WorkItemRead::inWorkspace($this->workspace, relatedVisibility: $this->visibleIssues(...))
            ->join('projects as p', function ($join): void {
                $join->on('p.id', '=', 'i.project_id')->on('p.workspace_id', '=', 'i.workspace_id');
            })->join('project_members as pm', function ($join): void {
                $join->on('pm.project_id', '=', 'p.id')->on('pm.workspace_id', '=', 'p.workspace_id');
            })->whereNull('p.deleted_at')->whereNull('p.archived_at')->whereNull('pm.deleted_at')
            ->where('pm.is_active', true)->where('pm.member_id', $this->actor)->whereIn('pm.role', [5, 15, 20]);
        return $this->visibleIssues($issues, 'i');
    }

    private function visibleIssues(Builder $issues, string $alias): Builder
    {
        return $issues->where(function (Builder $visible) use ($alias): void {
            $visible->where('p.guest_view_all_features', true)->orWhere($alias.'.created_by_id', $this->actor);
            if ($this->role > 5) {
                $visible->orWhere('pm.role', '>', 5);
            }
        });
    }
}
