<?php

namespace App\Planning;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class ModuleLinks
{
    public function handle(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $read = $request->isMethod('GET');
            $group = PlanningGroup::resolve($request, !$read, $read);
            $module = $group->find($request->route('group'));
            $id = $request->route('link');
            $query = $group->rows('module_links')->where('module_id', $module->id);
            if ($id) {
                $query->where('id', $id);
                (clone $query)->firstOrFail();
            }
            if ($request->isMethod('DELETE')) {
                $query->update(['deleted_at' => now(), 'updated_at' => now()]);
                return response()->noContent();
            }
            if (!$read) {
                $input = $request->only(['url', 'title', 'metadata']);
                if (isset($input['url']) && is_string($input['url']) && !str_contains($input['url'], '://')) {
                    $input['url'] = 'http://'.$input['url'];
                }
                $validator = Validator::make($input, ['url' => [$request->isMethod('PATCH') ? 'sometimes' : 'required', 'url:http,https', 'max:200'],
                    'title' => ['nullable', 'string', 'max:255'], 'metadata' => ['array']]);
                if ($validator->fails()) {
                    return response()->json($validator->errors(), 400);
                }
                $data = $validator->validated();
                if (isset($data['metadata'])) {
                    $data['metadata'] = json_encode((object) $data['metadata'], JSON_THROW_ON_ERROR);
                }
                if ($id) {
                    $query->update($data + ['updated_at' => now(), 'updated_by_id' => $group->access->actor]);
                } else {
                    $id = (string) Str::uuid();
                    $query->insert($data + $group->stamp() + ['module_id' => $module->id, 'id' => $id, 'metadata' => '{}']);
                    $query->where('id', $id);
                }
            }
            $rows = $query->orderByDesc('created_at')->get()->each(static function ($row) {
                foreach (['module', 'project', 'workspace', 'created_by', 'updated_by'] as $field) {
                    $row->{$field} = $row->{$field.'_id'};
                    unset($row->{$field.'_id'});
                }
                $row->metadata = json_decode($row->metadata, flags: JSON_THROW_ON_ERROR);
            });
            return response()->json($id ? $rows->first() : $rows, $request->isMethod('POST') ? 201 : 200);
        });
    }
}
