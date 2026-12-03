<?php

namespace App\Views;

use App\Personal\RecentVisits;
use App\WorkItems\WorkItemController;
use App\Workspaces\MembershipDefaults;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class SavedViews
{
    private const JSON_FIELDS = ['filters', 'query', 'display_filters', 'display_properties', 'rich_filters', 'logo_props'];

    public function read(Request $request): JsonResponse
    {
        if ($id = $request->route('view')) {
            return DB::transaction(function () use ($request, $id): JsonResponse {
                $scope = ViewScope::resolve($request, true);
                $row = $scope->views()->where('id', $id)->lockForUpdate()->firstOrFail();
                RecentVisits::record($scope->workspace, $scope->actor, $scope->access?->project->id, 'view', $id);
                return response()->json($this->resource($row));
            });
        }
        $query = ViewScope::resolve($request)->views();
        $order = $request->query('order_by', '-created_at');
        $field = is_string($order) ? ltrim($order, '-') : '';
        abort_unless(in_array($field, ['created_at', 'updated_at', 'name', 'sort_order'], true), 400);
        $fields = $request->query('fields', '');
        abort_unless(is_string($fields), 400);
        $only = $fields === '' ? [] : array_flip(explode(',', $fields));
        $rows = $query->orderBy($field, str_starts_with($order, '-') ? 'desc' : 'asc')->orderBy('id')->get();
        return response()->json($rows->map(function ($row) use ($only) {
            $data = $this->resource($row);
            return $only ? array_intersect_key($data, $only) : $data;
        }));
    }

    public function write(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $scope = ViewScope::resolve($request, true);
            $id = $request->route('view');
            $row = $id ? $scope->views()->where('id', $id)->lockForUpdate()->firstOrFail() : null;
            if ($request->isMethod('DELETE')) {
                abort_unless($row->owned_by_id === $scope->actor || $scope->role === 20, 403);
                $scope->rows('issue_views')->where('id', $id)->update(['deleted_at' => now(), 'updated_by_id' => $scope->actor, 'updated_at' => now()]);
                $scope->rows('user_favorites')->where('entity_type', 'view')->where('entity_identifier', $id)->delete();
                $scope->rows('user_recent_visits')->where('entity_name', 'view')->where('entity_identifier', $id)->delete();
                return response()->noContent();
            }
            if ($row) {
                abort_unless($row->owned_by_id === $scope->actor, 403);
                abort_if($row->is_locked, 400, 'View is locked');
            }
            $rules = ['name' => [!$row || $request->isMethod('PUT') ? 'required' : 'sometimes', 'filled', 'string', 'max:255'],
                'description' => 'nullable|string', 'sort_order' => 'numeric', 'access' => 'integer|in:0,1'];
            $validator = Validator::make($request->all(), $rules + array_fill_keys(array_diff(self::JSON_FIELDS, ['query']), 'array'));
            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }
            $data = $validator->validated();
            if (array_key_exists('description', $data)) {
                $data['description'] ??= '';
            }
            if (array_key_exists('filters', $data)) {
                $data['query'] = ViewFilters::apply($data['filters'],scope:$scope);
                if (!array_key_exists('rich_filters', $data)) {
                    if ($row && ($previous = json_decode($row->rich_filters, true))
                        && $previous != ViewFilters::expression(json_decode($row->filters, true))) {
                        abort(409, 'Supply the existing structured filter when changing legacy conditions.');
                    }
                    $data['rich_filters'] = ViewFilters::expression($data['filters']);
                }
            }
            if (!$row) {
                $lastOrder = $scope->rows('issue_views')->max('sort_order');
                $data += ['access' => 1, 'description' => '', 'query' => [], 'filters' => [], 'rich_filters' => [], 'logo_props' => [],
                    'sort_order' => $lastOrder === null ? 65535 : $lastOrder + 10000] + MembershipDefaults::properties();
            }
            if (!$scope->access && (!$row || isset($data['display_filters']))) {
                $data['display_filters']['layout'] = 'spreadsheet';
            }
            $now = now();
            foreach (array_intersect(array_keys($data), self::JSON_FIELDS) as $field) {
                $data[$field] = json_encode((object) $data[$field], JSON_THROW_ON_ERROR);
            }
            if ($row) {
                $scope->rows('issue_views')->where('id', $id)->update($data + ['updated_at' => $now, 'updated_by_id' => $scope->actor]);
            } else {
                $id = (string) Str::uuid();
                DB::table('issue_views')->insert($data + ['id' => $id, 'workspace_id' => $scope->workspace, 'project_id' => $scope->access?->project->id,
                    'is_locked' => false, 'owned_by_id' => $scope->actor, 'created_by_id' => $scope->actor, 'created_at' => $now, 'updated_at' => $now]);
            }
            return response()->json($this->resource($scope->views()->where('id', $id)->firstOrFail()), $row ? 200 : 201);
        });
    }

    public function items(Request $request, WorkItemController $controller): JsonResponse
    {
        $scope = ViewScope::resolve($request);
        $items = $scope->issues()->selectSub(DB::table('projects')->select('identifier')->whereColumn('id', 'i.project_id'), 'project_identifier');
        $timezone = fn () => DB::table('users')->where('id', $scope->actor)->value('user_timezone') ?: 'UTC';
        if ($id = $request->route('view')) {
            $view = $scope->views()->where('id', $id)->firstOrFail();
            $filters = json_decode($view->filters, true, flags: JSON_THROW_ON_ERROR);
            $rich = json_decode($view->rich_filters, true, flags: JSON_THROW_ON_ERROR);
            if ($rich) {
                RichViewFilters::apply($rich, $items, $timezone());
            } else {
                ViewFilters::apply($filters, $items,$scope);
                if (!empty($filters['parent']) && is_array($filters['parent'])) {
                    $items->whereIn('i.parent_id', $scope->issues()->select('i.id')->whereIn('i.id', $filters['parent']));
                }
            }
            $display = json_decode($view->display_filters, true, flags: JSON_THROW_ON_ERROR);
            if (!$request->query->has('order_by') && isset($display['order_by'])) {
                $request->query->set('order_by', $display['order_by']);
            }
        }
        $filters = $request->query->all();
        if (isset($filters['layout'])) {
            abort_unless(in_array($filters['layout'], ['list', 'kanban', 'calendar', 'spreadsheet', 'gantt'], true), 400);
        }
        if (isset($filters['sub_issue'])) {
            abort_unless(in_array($filters['sub_issue'], ['false', 'true'], true), 400);
            if ($filters['sub_issue'] === 'false') {
                $items->whereNull('i.parent_id');
            }
        }
        if (isset($filters['filters'])) {
            $rich = is_string($filters['filters']) ? json_decode($filters['filters']) : null;
            abort_unless($rich instanceof \stdClass, 400, 'Invalid workspace filter expression');
            if ((array) $rich) {
                RichViewFilters::apply(json_decode($filters['filters'], true), $items, $timezone());
            }
        }
        foreach (['order_by', 'per_page', 'cursor', 'issue_search', 'priority', 'state', 'sub_issue', 'filters', 'layout'] as $key) {
            unset($filters[$key]);
        }
        foreach ($filters as $key => $value) {
            if (!in_array($key, ['name', 'start_date', 'target_date','notified'], true) && is_string($value)) {
                $filters[$key] = explode(',', $value);
            }
        }
        ViewFilters::apply($filters, $items,$scope);
        if (!empty($filters['parent']) && is_array($filters['parent'])) {
            $items->whereIn('i.parent_id', $scope->issues()->select('i.id')->whereIn('i.id', $filters['parent']));
        }
        return $controller->filteredList($request, $scope->access, $items);
    }

    public function favorite(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $scope = ViewScope::resolve($request, !$request->isMethod('GET'));
            abort_unless($scope->role >= 15, 403);
            if ($request->isMethod('GET')) {
                return response()->json($scope->favorites()->whereIn('entity_identifier', $scope->views()->select('issue_views.id'))->orderBy('sequence')->get());
            }
            $id = $request->route('view') ?? $request->input('view');
            abort_unless(is_string($id) && Str::isUuid($id), 400);
            $scope->views()->where('id', $id)->firstOrFail();
            $favorite = $scope->favorites()->where('entity_identifier', $id);
            if ($request->isMethod('DELETE')) {
                $favorite->delete();
            } elseif (!$favorite->exists()) {
                $last = DB::table('user_favorites')->where('workspace_id', $scope->workspace)->whereNull('deleted_at')->max('sequence');
                DB::table('user_favorites')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $scope->workspace,
                    'project_id' => $scope->access->project->id, 'entity_type' => 'view', 'entity_identifier' => $id,
                    'user_id' => $scope->actor, 'is_folder' => false, 'sequence' => $last === null ? 65535 : $last + 10000,
                    'created_at' => now(), 'updated_at' => now(), 'created_by_id' => $scope->actor]);
            }
            return response()->noContent();
        });
    }

    private function resource(object $row): array
    {
        $data = (array) $row;
        $data['is_favorite'] = (bool) $data['is_favorite'];
        $data['is_locked'] = (bool) $data['is_locked'];
        foreach (self::JSON_FIELDS as $field) {
            $data[$field] = json_decode($data[$field], flags: JSON_THROW_ON_ERROR);
        }
        if ($row->project_id === null) {
            $data['display_filters']->layout = 'spreadsheet';
        }
        foreach (['owned_by', 'created_by', 'updated_by', 'project', 'workspace'] as $field) {
            $data[$field] = $data[$field.'_id'];
            unset($data[$field.'_id']);
        }
        return $data;
    }
}
