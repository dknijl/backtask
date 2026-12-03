<?php

namespace App\Personal;

use App\WorkItems\CommentContent;
use App\WorkItems\ProjectAccess;
use App\WorkItems\ProjectCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class Stickies
{
    public function __invoke(Request $request, CommentContent $content): Response
    {
        return DB::transaction(function () use ($request, $content) {
            $scope = WorkspaceData::current($request, !$request->isMethodSafe());
            $rows = $scope->own('stickies', 'owner_id');
            $id = $request->route('record');
            if ($id) {
                $rows->where('id', $id);
                $old = (clone $rows)->firstOrFail();
            }
            $external = $request->routeIs('external.*');
            $resource = static function ($row) use ($external) {
                if ($external) {
                    $bytes = $row->description_binary;
                    $row->description_binary = $bytes === null ? null : base64_encode(is_resource($bytes) ? stream_get_contents($bytes) : $bytes);
                } else {
                    unset($row->description_binary);
                }
                return WorkspaceData::resource($row, ['description','logo_props'], ['workspace','owner','created_by','updated_by']);
            };
            if ($request->isMethodSafe()) {
                if ($id) {
                    return response()->json($resource($old));
                }
                if ($query = $request->query('query')) {
                    abort_unless(is_string($query), 400);
                    $rows->whereLike('description_stripped', '%'.addcslashes($query, '%_').'%');
                }
                if (!$request->query->has('per_page')) {
                    $request->query->set('per_page', 20);
                }
                return ProjectCollection::page($request, $rows->orderByDesc($external ? 'created_at' : 'sort_order')->orderBy('id'), $resource);
            }
            if ($request->isMethod('DELETE')) {
                $rows->update(['deleted_at' => now(), 'updated_at' => now(), 'updated_by_id' => $scope->actor]);
                return response()->noContent();
            }
            $v = Validator::make($request->all(), ['name' => 'nullable|string|max:2000','description_html' => 'nullable|string|max:1048576',
                'description_binary'=>'nullable|string|max:13981016','description' => 'array','logo_props' => 'array','sort_order' => 'numeric','color' => 'nullable|string|max:255','background_color' => 'nullable|string|max:255']);
            if ($v->fails()) {
                ProjectAccess::reject($v->errors()->toArray(), 400);
            }
            $data = $v->validated();
            $setBinary = array_key_exists('description_binary', $data);
            $binary = $data['description_binary'] ?? null;
            unset($data['description_binary']);
            if ($binary !== null && $binary !== '') {
                $bytes = base64_decode($binary,true);
                if ($bytes === false || strlen($bytes) < 4 || strlen($bytes) > 10485760 ||
                    preg_match('/<html|<!doctype|<script|javascript:|data:|<iframe/i', substr($bytes,0,200))) {
                    ProjectAccess::reject(['description_binary'=>['Invalid binary data']],400);
                }
            }
            if (array_key_exists('description_html', $data)) {
                $html = $content->render($data['description_html'] ?? '');
                $data['description_html'] = $html['comment_html'];
                $data['description_stripped'] = $html['comment_stripped'];
            }
            foreach (['description','logo_props'] as $field) {
                if (isset($data[$field])) {
                    $data[$field] = json_encode((object) $data[$field], JSON_THROW_ON_ERROR);
                }
            }
            if (!$id) {
                $id = (string) Str::uuid();
                DB::table('stickies')->insert($data + ['id' => $id,'workspace_id' => $scope->workspace->id,'owner_id' => $scope->actor,
                    'description' => '{}','logo_props' => '{}','description_html' => '<p></p>','sort_order' => 65535 + (float) (clone $rows)->max('sort_order'),
                    'created_by_id' => $scope->actor,'created_at' => now(),'updated_at' => now()]);
                $rows->where('id', $id);
            } else {
                $rows->update($data + ['updated_at' => now(), 'updated_by_id' => $scope->actor]);
            }
            if ($setBinary) {
                DB::update("UPDATE stickies SET description_binary = decode(?, 'base64') WHERE id = ? AND workspace_id = ? AND owner_id = ?",
                    [$binary, $id, $scope->workspace->id, $scope->actor]);
            }
            return response()->json($resource($rows->firstOrFail()), $request->isMethod('POST') ? 201 : 200);
        }, 3);
    }
}
