<?php

namespace App\Personal;

use App\WorkItems\ProjectAccess;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class HomeWidgets
{
    public function preferences(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $scope = WorkspaceData::current($request, true);
            $rows = $scope->own('workspace_home_preferences', 'user_id');
            $current = (clone $rows)->pluck('key')->all();
            foreach (['quick_links','recents','my_stickies'] as $i => $key) {
                if (!in_array($key, $current, true)) {
                    DB::table('workspace_home_preferences')->insert(['id' => (string) Str::uuid(), 'key' => $key,
                        'workspace_id' => $scope->workspace->id,'user_id' => $scope->actor,'created_at' => now(),'updated_at' => now(),
                        'created_by_id' => $scope->actor,'sort_order' => 999 - $i,'is_enabled' => true,'config' => '{}']);
                }
            }
            $resource = static function ($row) {
                $row->config = json_decode($row->config);
                $row->is_enabled = (bool) $row->is_enabled;
                return $row;
            };
            $fields = ['key','is_enabled','config','sort_order'];
            if ($key = $request->route('key')) {
                $rows->where('key', $key);
                if ($request->isMethod('PATCH')) {
                    $v = Validator::make($request->all(), ['config' => 'array','sort_order' => 'numeric','is_enabled' => 'boolean']);
                    if ($v->fails()) {
                        ProjectAccess::reject($v->errors()->toArray(), 400);
                    }
                    $data = $v->validated();
                    if (isset($data['config'])) {
                        $data['config'] = json_encode((object) $data['config']);
                    }
                    $rows->update($data + ['updated_at' => now(),'updated_by_id' => $scope->actor]);
                }
                return response()->json($resource($rows->firstOrFail($fields)));
            }
            return response()->json($rows->orderByDesc('sort_order')->get($fields)->map($resource));
        }, 3);
    }

    public function scopedList(Request $request): JsonResponse
    {
        $scope = WorkspaceData::current($request);
        $kind = $request->route('kind');
        return response()->json($scope->projectRows($kind)->orderBy('name')->get());
    }
}
