<?php

namespace App\Space;

use App\Auth\MemberSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class PublicBoardController
{
    public function metadata(string $anchor): Response
    {
        $board = PublishedBoard::active()->where('b.anchor', $anchor)->first();
        return $board ? response()->json(PublishedBoard::metadata($board))
            : response()->json(['error' => 'Project is not published'], 404);
    }

    public function page(Request $request, string $anchor): Response
    {
        $board = PublishedBoard::active()->where('b.anchor', $anchor)->first();
        if (!$board) {
            return response()->view('surface', ['surface' => 'space', 'boot' => ['screen' => 'not-found', 'locale' => 'ja']], 404, ['Cache-Control' => 'no-store']);
        }
        $project = PublishedBoard::metadata($board);
        $rows = $this->filtered($request, $board)->latest('i.created_at')->orderBy('i.id')->limit(100)->get();
        $items = PublishedBoard::summaries($board, $rows)->all();
        $boot = ['screen' => 'published-board', 'locale' => 'ja', 'anchor' => $anchor, 'project' => $project,
            'spacePath' => '/'.config('plane.space_path'), 'settings' => PublishedBoard::publicSettings($board), 'items' => $items];
        $id = $request->query('peekId');
        $peek = is_string($id) && Str::isUuid($id) ? PublishedBoard::items($board)->where('i.id', $id)->first() : null;
        return response()->view('surface', ['surface' => 'space', 'boot' => $boot, 'project' => $project, 'peek' => $peek], headers: ['Cache-Control' => 'no-store']);
    }

    public function lookup(Request $request, MemberSession $session): Response
    {
        $user = $session->user() ?? abort(404);
        $board = PublishedBoard::active()->where('w.slug', $request->route('slug'))->where('p.id', $request->route('project'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('project_members as pm')->whereColumn('pm.project_id', 'p.id')
                ->whereColumn('pm.workspace_id', 'w.id')->where('pm.member_id', $user->id)->where('pm.is_active', true)->whereNull('pm.deleted_at'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('workspace_members as wm')->whereColumn('wm.workspace_id', 'w.id')
                ->where('wm.member_id', $user->id)->where('wm.is_active', true)->whereNull('wm.deleted_at'))->first() ?? abort(404);
        if ($request->routeIs('space.legacy')) {
            return redirect()->route('space.board', ['anchor' => $board->anchor] + $request->only(['board', 'peekId']));
        }
        return response()->json(PublishedBoard::publicSettings($board));
    }

    public function settings(string $anchor): Response
    {
        return response()->json(PublishedBoard::publicSettings(PublishedBoard::byAnchor($anchor)));
    }

    public function issues(Request $request, string $anchor): Response
    {
        $board = PublishedBoard::byAnchor($anchor);
        $query = $this->filtered($request, $board);
        $size = filter_var($request->query('per_page', 1000), FILTER_VALIDATE_INT);
        $cursor = $request->query('cursor', "$size:0:0");
        abort_unless(is_int($size) && $size > 0 && $size <= 1000 && is_string($cursor)
            && preg_match('/^(\d{1,4}):(\d{1,9}):[01]$/D', $cursor, $parts) && (int) $parts[1] <= 1000, 400);
        $page = (int) $parts[2];
        $total = $query->count();
        $group = $request->query('group_by');
        abort_unless(in_array($group, [null, 'state', 'state_id'], true), 400);
        if ($group !== null) {
            $ranked = (clone $query)->selectRaw('row_number() over (partition by i.state_id order by i.created_at desc, i.id) as row_number');
            $rows = DB::query()->fromSub($ranked, 'ranked')->whereBetween('row_number', [$page * $size + 1, ($page + 1) * $size])->orderBy('row_number')->get();
            $window = PublishedBoard::summaries($board, $rows)->groupBy('state_id');
            $counts = (clone $query)->select('i.state_id')->selectRaw('count(*) as count')->groupBy('i.state_id')->pluck('count', 'state_id');
            $items = (object) $counts->map(fn ($count, $state) => ['results' => $window->get($state, []), 'total_results' => (int) $count])->all();
            $pageCount = (int) ($counts->max() ?? 0);
            $count = $window->sum(fn ($rows) => $rows->count());
        } else {
            $items = PublishedBoard::summaries($board, $query->latest('i.created_at')->orderBy('i.id')->offset($page * $size)->limit($size)->get());
            $count = $items->count();
            $pageCount = $total;
        }
        return response()->json(['results' => $items, 'count' => $count, 'total_results' => $total, 'total_count' => $total,
            'total_pages' => (int) ceil($pageCount / $size), 'next_cursor' => sprintf('%d:%d:0', $size, $page + 1),
            'prev_cursor' => sprintf('%d:%d:1', $size, $page - 1), 'next_page_results' => ($page + 1) * $size < $pageCount,
            'prev_page_results' => $page > 0, 'grouped_by' => $group, 'sub_grouped_by' => null, 'extra_stats' => null]);
    }

    private function filtered(Request $request, object $board): Builder
    {
        $query = PublishedBoard::items($board);
        return PublishedBoard::filter($query, $request);
    }

    public function members(string $anchor): Response
    {
        $board = PublishedBoard::byAnchor($anchor);
        $members = DB::table('project_members as pm')->join('users as u', 'u.id', '=', 'pm.member_id')
            ->where('pm.project_id', $board->entity_identifier)->where('pm.workspace_id', $board->workspace_id)
            ->where('pm.is_active', true)->where('u.is_active', true)->whereNull('pm.deleted_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('workspace_members as wm')->whereColumn('wm.member_id', 'pm.member_id')
                ->whereColumn('wm.workspace_id', 'pm.workspace_id')->where('wm.is_active', true)->whereNull('wm.deleted_at'))
            ->get(['pm.id', 'pm.member_id as member', 'u.display_name as member__display_name', 'u.avatar as member__avatar']);
        return response()->json($members);
    }

    public function issue(string $anchor, string $issue): Response
    {
        $board = PublishedBoard::byAnchor($anchor);
        $item = PublishedBoard::items($board)->where('i.id', $issue)->first() ?? abort(404);
        $summary = PublishedBoard::itemSummary($item);
        foreach (['votes' => 'vote', 'reactions' => 'reaction'] as $key => $field) {
            $setting = 'is_'.$key.'_enabled';
            $summary[$key] = $board->$setting ? DB::table('issue_'.$key)->where('workspace_id', $board->workspace_id)
                ->where('project_id', $board->entity_identifier)->where('issue_id', $issue)->whereNull('deleted_at')
                ->orderByDesc('created_at')->orderBy('id')->get(['issue_id as issue', $field, 'actor_id as actor',
                    'workspace_id as workspace', 'project_id as project']) : [];
        }
        return response()->json($summary + ['description_html' => $item->description_html,
            'description_rendered' => PublicDescription::render($item->description_html, $anchor),
            'state' => $item->state_id, 'project' => $item->project_id, 'workspace' => $item->workspace_id]);
    }

    public function properties(Request $request, string $anchor): Response
    {
        $board = PublishedBoard::byAnchor($anchor);
        $name = $request->route('property');
        $query = DB::table($name)->where('workspace_id', $board->workspace_id)->where('project_id', $board->entity_identifier)->whereNull('deleted_at');
        $columns = match ($name) {
            'states' => ['id', 'name', 'group', 'color', 'sequence'],
            'labels' => ['id', 'name', 'color', 'parent_id as parent'],
            'cycles', 'modules' => ['id', 'name'],
        };
        if ($name === 'states') {
            $query->where('is_triage', false)->where('group', '!=', 'triage')->orderBy('sequence');
        }
        return response()->json($query->get($columns));
    }
}
