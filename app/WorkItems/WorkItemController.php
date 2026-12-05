<?php

namespace App\WorkItems;

use App\Personal\RecentVisits;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class WorkItemController
{
    public function index(Request $request): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $response = $this->filteredList($request, $access, WorkItemRead::query($access));
        if (!$access->external && $response->isSuccessful()) {
            RecentVisits::record($access->project->workspace_id, $access->actor, $access->project->id, 'project', $access->project->id);
        }
        return $response;
    }

    public function filteredList(Request $request, ?ProjectAccess $access, Builder $query): JsonResponse
    {
        if ($access?->external && ($unsupported = array_values(array_filter(['pql', 'filters'], fn ($key) => $request->filled($key))))) {
            return response()->json(['pql' => 'PQL and structured filters are not supported on this Backtask edition. Remove the pql/filters parameter and filter results client-side, or use a Plane edition that supports work item query filtering.',
                'unsupported_parameters' => $unsupported], 400);
        }
        $this->filter($request,$access,$query);
        $order = $request->query('order_by', '-created_at');
        $column = is_string($order) ? ltrim($order, '-') : '';
        if (!in_array($column, ['created_at', 'updated_at', 'name', 'sequence_id', 'sort_order', 'target_date', 'start_date'], true)) {
            ProjectAccess::reject(['detail' => 'Invalid order_by.'], 400);
        }
        $size = filter_var($request->query('per_page', 1000), FILTER_VALIDATE_INT);
        $cursor = $request->query('cursor', "$size:0:0");
        if ($size === false || $size < 1 || $size > 1000 || !is_string($cursor)
            || !preg_match('/^(\d{1,4}):(\d{1,9}):[01]$/D', $cursor, $parts) || $parts[1] > 1000) {
            ProjectAccess::reject(['detail' => 'Invalid pagination parameter.'], 400);
        }
        $page = (int) $parts[2];
        $count = $query->count();
        $items = $query->orderBy('i.'.$column, str_starts_with($order, '-') ? 'desc' : 'asc')->orderBy('i.id')
            ->offset($size * $page)->limit($size)->get()->map(fn ($row) => WorkItemRead::resource($row, $access?->external ?? false));
        return response()->json(['grouped_by' => null, 'sub_grouped_by' => null, 'total_count' => $count,
            'next_cursor' => sprintf('%d:%d:0', $size, $page + 1), 'prev_cursor' => sprintf('%d:%d:1', $size, $page - 1),
            'next_page_results' => ($page + 1) * $size < $count, 'prev_page_results' => $page > 0, 'count' => $items->count(),
            'total_pages' => (int) ceil($count / $size), 'total_results' => $count, 'extra_stats' => null, 'results' => $items]);
    }

    public function filter(Request $request, ?ProjectAccess $access, Builder $query): void
    {
        if ($access && !$access->external) \App\Backtask\IssueAttributes::filter($access,$request,$query);
        if ($access && !$access->external && $request->hasAny(['keyword','due_from','due_to','hierarchy'])) {
            \App\Backtask\IssueSearch::apply($request,$access,$query);
        }
        $links = ['assignees' => ['issue_assignees','assignee_id'], 'labels' => ['issue_labels','label_id'],
            'cycle' => ['cycle_issues','cycle_id'], 'module' => ['module_issues','module_id']];
        foreach (['issue_search', ...array_keys($links), 'priority', 'state', 'order_by', 'per_page', 'cursor'] as $key) {
            if ($request->query->has($key) && !is_scalar($request->query->all()[$key])) {
                ProjectAccess::reject(['detail' => 'Invalid '.$key.'.'], 400);
            }
        }
        if ($search = $request->query('issue_search')) {
            $query->where(function ($filter) use ($search, $access): void {
                $filter->whereLike('i.name', '%'.addcslashes($search, '\\%_').'%');
                $prefix = $access ? preg_quote($access->project->identifier, '~').'-|' : '';
                if (preg_match('~^(?:'.$prefix.'#)?([0-9]{1,10})$~i', $search, $id)) {
                    $filter->orWhere('i.sequence_id', (int) $id[1]);
                }
            });
        }
        foreach (['priority' => 'i.priority', 'state' => 'i.state_id'] as $parameter => $column) {
            if ($request->filled($parameter)) {
                $values = explode(',', $request->query($parameter));
                if ($parameter === 'state' && array_filter($values, fn ($id) => !\Illuminate\Support\Str::isUuid($id))) {
                    ProjectAccess::reject(['detail' => 'Invalid state.'], 400);
                }
                $query->whereIn($column, $values);
            }
        }
        foreach ($links as $field => [$table, $column]) {
            if (!$request->filled($field)) continue;
            $ids = explode(',', $request->query($field));
            if (array_filter($ids, fn ($id) => !\Illuminate\Support\Str::isUuid($id))) {
                ProjectAccess::reject(['detail' => 'Invalid '.$field.'.'], 400);
            }
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from($table.' as link')
                ->whereColumn('link.workspace_id', 'i.workspace_id')->whereColumn('link.project_id', 'i.project_id')
                ->whereColumn('link.issue_id', 'i.id')->whereNull('link.deleted_at')->whereIn('link.'.$column, $ids));
        }
    }

    public function show(Request $request): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $record = !$access->external && $request->route('issue')
            ? WorkItemRead::query($access, null)->where('i.id', $request->route('issue'))->firstOrFail()
            : WorkItemRead::one($access, $request->route('issue') ? 'id' : 'sequence_id', $request->route('issue') ?? $request->route('sequence'));
        $resource = WorkItemRead::resource($record, $access->external);
        if (!$access->external) {
            $resource['is_subscribed'] = DB::table('issue_subscribers')->where('workspace_id',$record->workspace_id)
                ->where('project_id',$record->project_id)->where('issue_id',$record->id)->where('subscriber_id',$access->actor)->whereNull('deleted_at')->exists();
            if (!$record->archived_at) {
                RecentVisits::record($access->project->workspace_id, $access->actor, $access->project->id, 'issue', $record->id);
            }
            $description = app(WorkItemDescription::class);
            $resource['description_display_html'] = $description->html($record->description_html ?? '');
            $resource['description_editable'] = $description->canEdit($record);
        }
        return response()->json($resource);
    }

    public function save(Request $request, WorkItemWrite $writer): JsonResponse
    {
        $issue = $writer->save($request);
        $external = $request->routeIs('external.*');
        if (!$external && $request->isMethod('patch')) {
            return response()->json(null, 204);
        }
        return response()->json(WorkItemRead::resource($issue, $external), $request->isMethod('post') ? 201 : 200);
    }
}
