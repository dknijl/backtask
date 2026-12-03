<?php

namespace App\WorkItems;

use App\Auth\MemberSession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class ProjectAccess
{
    public function __construct(public object $project, public string $actor, public bool $external) {}

    public static function resolve(Request $request, bool $lock = false, bool $allowArchived = false, ?string $slug = null, ?string $projectId = null): self
    {
        $external = $request->routeIs('external.*');
        if ($external) {
            $actor = $request->attributes->get('key_user');
        } else {
            $session = app(MemberSession::class);
            $actor = ($lock ? $session->lockedUser() : $session->user())?->id;
        }
        if (!$actor) {
            self::reject(['detail' => 'Authentication credentials were not provided.'], $external ? 403 : 401);
        }
        $query = DB::table('projects as p')->join('workspaces as w', 'w.id', '=', 'p.workspace_id')
            ->join('workspace_members as wm', 'wm.workspace_id', '=', 'w.id')
            ->join('project_members as pm', 'pm.project_id', '=', 'p.id')
            ->whereColumn('pm.workspace_id', 'p.workspace_id')->where('w.slug', $slug ?? $request->route('slug'))
            ->where('wm.member_id', $actor)->where('pm.member_id', $actor)->where('wm.is_active', true)->where('pm.is_active', true)
            ->whereNull('w.deleted_at')->whereNull('p.deleted_at')->when(!$allowArchived, fn ($q) => $q->whereNull('p.archived_at'))
            ->whereNull('wm.deleted_at')->whereNull('pm.deleted_at')
            ->select('p.id', 'p.workspace_id', 'w.slug as workspace_slug', 'p.archived_at', 'p.name', 'p.identifier', 'p.issue_list_panel_enabled', 'p.guest_view_all_features', 'pm.role', 'wm.role as workspace_role');
        if ($project = $projectId ?? $request->route('project')) {
            $query->where('p.id', $project);
        } else {
            $query->where('p.identifier', $request->route('identifier'));
        }
        if ($workspace = $request->attributes->get('key_workspace')) {
            $query->where('p.workspace_id', $workspace);
        }
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if (!$row || !in_array((int) $row->workspace_role, [5, 15, 20], true)
            || !in_array((int) $row->role, [5, 15, 20], true)) {
            self::denied();
        }
        if ((int) $row->workspace_role === 5) {
            $row->role = 5;
        }
        return new self($row, $actor, $external);
    }

    public function mayWrite(?object $issue): void
    {
        if ($this->project->role < 15 && ($this->external ||
            ($this->project->workspace_role < 20 && $issue?->created_by_id !== $this->actor))) {
            self::denied();
        }
    }

    public static function denied(): never
    {
        self::reject(['error' => "You don't have the required permissions."], 403);
    }

    public static function reject(array $body, int $status): never
    {
        $request=request();
        if ($request->isMethod('GET') && !$request->expectsJson() && !$request->is('api','api/*','auth/*','live/*','internal/*')) {
            abort($status);
        }
        throw new HttpResponseException(response()->json($body, $status));
    }
}
