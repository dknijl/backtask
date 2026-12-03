<?php

namespace App\Auth;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class PersonalTokens
{
    public function read(Request $request, MemberSession $session): JsonResponse
    {
        $actor = $session->user();
        abort_unless($actor, 401);
        $query = DB::table('api_tokens')->where('user_id', $actor->id)->whereNull('deleted_at');
        if ($id = $request->route('token')) {
            $result = $this->resource($query->where('id', $id)->firstOrFail());
        } else {
            $result = $query->orderByDesc('created_at')->orderBy('id')->get()->map(fn ($row) => $this->resource($row));
        }
        return response()->json($result, headers: ['Cache-Control' => 'private, no-store']);
    }

    public function write(Request $request, MemberSession $session): JsonResponse|Response
    {
        return DB::transaction(function () use ($request, $session) {
            $actor = $session->lockedUser();
            abort_unless($actor, 401);
            $id = $request->route('token');
            $tokens = DB::table('api_tokens')->where('user_id', $actor->id)->whereNull('deleted_at');
            if ($id) {
                $tokens->where('id', $id);
                (clone $tokens)->lockForUpdate()->firstOrFail();
            }
            if ($request->isMethod('DELETE')) {
                $tokens->update(['is_active' => false, 'deleted_at' => now(), 'updated_at' => now(), 'updated_by_id' => $actor->id]);
                return response()->noContent();
            }
            $rules = ['label' => 'sometimes|required|string|max:255', 'description' => 'nullable|string'];
            if (!$id) {
                $rules['expired_at'] = ['nullable', 'date'];
            }
            $validator = Validator::make($request->all(), $rules);
            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }
            $data = $validator->validated();
            if (array_key_exists('description', $data)) {
                $data['description'] ??= '';
            }
            if ($id) {
                $tokens->update($data + ['updated_by_id' => $actor->id, 'updated_at' => now()]);
            } else {
                $id = (string) Str::uuid();
                $secret = 'plane_api_'.bin2hex(random_bytes(16));
                if (isset($data['expired_at'])) {
                    $data['expired_at'] = CarbonImmutable::parse($data['expired_at'])->utc()->format('Y-m-d H:i:s.u');
                }
                DB::table('api_tokens')->insert($data + ['id' => $id, 'token' => $secret, 'user_id' => $actor->id,
                    'label' => bin2hex(random_bytes(16)), 'description' => '', 'user_type' => $actor->is_bot ? 1 : 0,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now(), 'created_by_id' => $actor->id]);
            }
            $result = $this->resource($tokens->where('id', $id)->firstOrFail());
            if (isset($secret)) {
                $result['token'] = $secret;
            }
            return response()->json($result, isset($secret) ? 201 : 200, ['Cache-Control' => 'private, no-store']);
        });
    }

    private function resource(object $row): array
    {
        $data = ['id' => $row->id, 'label' => $row->label, 'description' => $row->description,
            'user_type' => $row->user_type, 'user' => $row->user_id, 'workspace' => $row->workspace_id,
            'created_by' => $row->created_by_id, 'updated_by' => $row->updated_by_id, 'deleted_at' => null,
            'is_active' => (bool) $row->is_active && (!$row->expired_at || CarbonImmutable::parse($row->expired_at)->isFuture())];
        foreach (['created_at', 'updated_at', 'expired_at', 'last_used'] as $field) {
            $data[$field] = $row->$field === null ? null : CarbonImmutable::parse($row->$field)->utc()->format('Y-m-d\TH:i:s.u\Z');
        }
        return $data;
    }
}
