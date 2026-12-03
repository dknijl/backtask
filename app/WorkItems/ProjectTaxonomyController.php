<?php

namespace App\WorkItems;

use App\Auth\BrowserIdentity;
use App\Auth\MemberSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response as BrowserResponse;

final class ProjectTaxonomyController
{
    public function browser(Request $request, MemberSession $session): BrowserResponse
    {
        if (!$user = $session->user()) {
            return redirect('/?'.http_build_query(['next_path' => $request->getRequestUri()]));
        }
        $taxonomy = ProjectTaxonomy::resolve($request);
        $project = $taxonomy->access->project;
        $boot = ['screen' => $taxonomy->states ? 'states' : 'labels', 'projectId' => $project->id, 'workspaceSlug' => $request->route('slug'),
            'projectIdentifier' => $project->identifier, 'workspaceRole' => (int) $project->workspace_role, 'mayWrite' => $taxonomy->mayManage(),
            'user' => BrowserIdentity::serialize($user), 'locale' => DB::table('profiles')->where('user_id', $user->id)->value('language') ?: 'ja'];
        return response()->view('surface', ['surface' => 'web', 'boot' => $boot], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function read(Request $request): JsonResponse
    {
        $taxonomy = ProjectTaxonomy::resolve($request);
        if ($request->routeIs('member.taxonomy.intake')) {
            return response()->json($taxonomy->resource($taxonomy->intake()));
        }
        $rows = $taxonomy->rows();
        if ($id = $request->route('record')) {
            return response()->json($taxonomy->resource($rows->where('id', $id)->firstOrFail()));
        }
        $order = $request->query('order_by', $taxonomy->states ? 'sequence' : ($taxonomy->access->external ? '-created_at' : 'sort_order'));
        $sortable = ['name', 'created_at', 'updated_at', $taxonomy->states ? 'sequence' : 'sort_order'];
        if (!is_string($order) || !in_array(ltrim($order, '-'), $sortable, true)) {
            ProjectAccess::reject(['detail' => 'Invalid order_by.'], 400);
        }
        $rows->orderBy(ltrim($order, '-'), str_starts_with($order, '-') ? 'desc' : 'asc')->orderBy('id');
        if ($taxonomy->access->external) {
            return ProjectCollection::page($request, $rows, new ProjectResourceProjection($taxonomy->access, $request, $taxonomy->resource(...),
                fn (string $parent) => $taxonomy->rows()->where('id', $parent)->first(['id', 'project_id'])));
        }
        $result = $rows->get()->map($taxonomy->resource(...));
        if ($taxonomy->states) {
            $counts = $result->countBy('group');
            $positions = [];
            $result = $result->map(static function ($row) use (&$positions, $counts) {
                $group = $row['group'];
                $positions[$group] = ($positions[$group] ?? 0) + 1;
                return $row + ['order' => $positions[$group] / $counts[$group]];
            });
            if ($request->query('grouped') === 'true') {
                return response()->json((object) $result->groupBy('group')->all());
            }
        }
        return response()->json($result);
    }

    public function write(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $taxonomy = ProjectTaxonomy::resolve($request, true);
            $id = $request->route('record');
            $row = $id ? $taxonomy->rows()->where('id', $id)->firstOrFail() : null;
            if ($request->routeIs('member.taxonomy.default')) {
                $taxonomy->markDefault($id);
                return response()->noContent();
            }
            if ($request->isMethod('DELETE')) {
                $taxonomy->remove($row);
                return response()->noContent();
            }
            if ($request->routeIs('member.taxonomy.bulk')) {
                $validator = Validator::make($request->all(), ['label_data' => ['required', 'array', 'list'], 'label_data.*' => ['array'],
                    'label_data.*.name' => ['string', 'max:255'], 'label_data.*.description' => ['nullable', 'string']]);
                if ($validator->fails()) {
                    ProjectAccess::reject($validator->errors()->toArray(), 400);
                }
                $labels = [];
                foreach ($validator->validated()['label_data'] as $label) {
                    $name = $label['name'] ?? 'Migrated';
                    $existing = $taxonomy->rows()->whereRaw('lower(name) = lower(?)', [$name])->first();
                    $labels[] = $taxonomy->resource($existing ?: $taxonomy->save(['name' => $name, 'description' => $label['description'] ?? 'Migrated Issue',
                        'color' => '#'.bin2hex(random_bytes(3))], null));
                }
                return response()->json(['labels' => $labels], 201);
            }
            $saved = $taxonomy->save($request->all(), $row, $request->isMethod('PUT'));
            return response()->json($taxonomy->resource($saved), !$row && !$taxonomy->states ? 201 : 200);
        }, 3);
    }
}
