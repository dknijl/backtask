<?php

namespace App\Http;

use App\Auth\BrowserIdentity;
use App\Auth\MemberSession;
use App\Workspaces\Workspaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class MemberProfileController
{
    private const BOOLEAN_FIELDS = ['is_app_rail_docked', 'is_tour_completed', 'is_onboarded', 'has_billing_address',
        'is_smooth_cursor_enabled', 'is_mobile_onboarded', 'mobile_timezone_auto_set',
        'has_marketing_email_consent', 'is_navigation_tour_completed', 'is_subscribed_to_changelog'];

    private const JSON_FIELDS = ['theme', 'onboarding_step', 'mobile_onboarding_step', 'billing_address', 'goals', 'product_tour'];

    public function update(Request $request, MemberSession $session): JsonResponse
    {
        return DB::transaction(function () use ($request, $session) {
            $user = $session->lockedUser();
            abort_unless($user, 401);
            $name = ['sometimes', 'string', 'max:255', 'not_regex:~https?://|www\.|\b(?:[\w-]+\.)+[a-z]{2,6}\b~i'];
            $validator = Validator::make($request->all(), [
                'first_name' => $name, 'last_name' => $name, 'display_name' => ['sometimes', 'string', 'max:255'],
                'user_timezone' => ['sometimes', 'timezone:all'], 'avatar_asset' => ['sometimes', 'nullable', 'uuid'],
                'cover_image_asset' => ['sometimes', 'nullable', 'uuid'], 'avatar' => ['sometimes', 'nullable', 'url:http,https'],
                'cover_image' => ['sometimes', 'nullable', 'string',
                    is_string($request->input('cover_image')) && preg_match('~^/static/cover-images/image_(?:[1-9]|[12][0-9])\.jpg$~D', $request->input('cover_image'))
                        ? 'max:255' : 'url:http,https'],
            ]);
            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }
            $values = $validator->validated();
            foreach (['avatar_asset' => 'USER_AVATAR', 'cover_image_asset' => 'USER_COVER'] as $key => $type) {
                if (!array_key_exists($key, $values)) {
                    continue;
                }
                $id = $values[$key];
                if ($id && !DB::table('file_assets')->where('id', $id)->where('user_id', $user->id)
                    ->where('entity_type', $type)->where('is_deleted', false)->whereNull('deleted_at')->exists()) {
                    return response()->json([$key => ['Invalid asset.']], 400);
                }
                $values[$key.'_id'] = $id;
                unset($values[$key]);
            }
            if (array_key_exists('avatar', $values)) {
                $values['avatar'] ??= '';
            }
            $user->forceFill($values)->save();
            return response()->json(BrowserIdentity::serialize($user));
        });
    }

    public function notifications(Request $request, MemberSession $session): JsonResponse
    {
        return DB::transaction(static function () use ($request, $session) {
            $read = $request->isMethod('GET');
            $user = $session->lockedUser();
            abort_unless($user, 401);
            $prefs = DB::table('user_notification_preferences')->where('user_id', $user->id)->whereNull('workspace_id')
                ->whereNull('project_id')->whereNull('deleted_at');
            $keys = ['property_change', 'state_change', 'comment', 'mention', 'issue_completed'];
            if (!$prefs->exists()) {
                DB::table('user_notification_preferences')->insert(array_fill_keys($keys, true) + [
                    'id' => (string) Str::uuid(), 'user_id' => $user->id, 'created_by_id' => $user->id,
                    'updated_by_id' => $user->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            if (!$read) {
                $validator = Validator::make($request->all(), array_fill_keys($keys, ['sometimes', 'boolean']) + ['digest_minutes'=>'sometimes|integer|in:5,60,1440']);
                if ($validator->fails()) {
                    return response()->json($validator->errors(), 400);
                }
                if ($request->has('digest_minutes')) {
                    DB::table('plane_digest_preferences')->upsert(['user_id'=>$user->id,'minutes'=>(int)$request->input('digest_minutes')],'user_id',['minutes']);
                }
                $prefs->update($validator->safe()->only($keys) + ['updated_at' => now(), 'updated_by_id' => $user->id]);
            }
            $row = $prefs->first() ?? abort(404);
            $row->digest_minutes=(int)(DB::table('plane_digest_preferences')->where('user_id',$user->id)->value('minutes') ?? 5);
            foreach ($keys as $key) {
                $row->$key = (bool) $row->$key;
            }
            foreach (['user', 'workspace', 'project', 'created_by', 'updated_by'] as $field) {
                $row->$field = $row->{$field.'_id'};
                unset($row->{$field.'_id'});
            }
            return response()->json($row);
        });
    }

    public function settings(MemberSession $session): JsonResponse
    {
        $user = $session->user();
        abort_unless($user, 401);
        $id = DB::table('profiles')->where('user_id', $user->id)->value('last_workspace_id');
        $workspace = Workspaces::homeWorkspace($user, $id);
        $last = $workspace && $workspace->id === $id ? $workspace : null;
        $values = ['last_workspace_id' => $last?->id, 'last_workspace_slug' => $last?->slug,
            'fallback_workspace_id' => $workspace?->id, 'fallback_workspace_slug' => $workspace?->slug,
            'invites' => \App\Workspaces\InvitationLifetime::active(DB::table('workspace_member_invites'))->where('email', $user->email)->whereNull('deleted_at')->count()];
        if ($last) {
            $values += ['last_workspace_name' => $last->name,
                'last_workspace_logo' => $last->logo_asset_id ? '/api/assets/v2/static/'.$last->logo_asset_id.'/' : ''];
        }
        return response()->json(['id' => $user->id, 'email' => $user->email, 'workspace' => $values]);
    }

    public function profile(Request $request, MemberSession $session): JsonResponse
    {
        return DB::transaction(function () use ($request, $session) {
            $read = $request->isMethod('GET');
            $user = $read ? $session->user() : $session->lockedUser();
            abort_unless($user, 401);
            $table = DB::table('profiles')->where('user_id', $user->id);
            if (!$read) {
                $rules = ['use_case' => ['nullable', 'string'], 'role' => ['nullable', 'string', 'max:300'],
                    'last_workspace_id' => ['nullable', 'uuid'], 'start_of_the_week' => ['integer', 'between:0,6'],
                    'notification_view_mode' => ['in:full,compact']];
                foreach (['language', 'billing_address_country', 'company_name', 'background_color'] as $field) {
                    $rules[$field] = ['string', 'max:255'];
                }
                foreach (self::BOOLEAN_FIELDS as $field) {
                    $rules[$field] = ['boolean'];
                }
                foreach (self::JSON_FIELDS as $field) {
                    $rules[$field] = $field === 'billing_address' ? ['nullable', 'array'] : ['array'];
                }
                $validator = Validator::make($request->all(), $rules);
                if ($validator->fails()) {
                    return response()->json($validator->errors(), 400);
                }
                $data = $validator->validated();
                $json = $request->isJson() ? json_decode($request->getContent()) : null;
                foreach (self::JSON_FIELDS as $field) {
                    if (isset($data[$field])) {
                        $data[$field] = json_encode($json->{$field} ?? $data[$field], JSON_THROW_ON_ERROR);
                    }
                }
                if (isset($data['last_workspace_id']) && !Workspaces::visibleTo($user)->where('w.id', $data['last_workspace_id'])->exists()) {
                    return response()->json(['last_workspace_id' => ['Invalid workspace.']], 400);
                }
                $table->update($data + ['updated_at' => now()]);
            }
            $row = (array) $table->firstOrFail();
            foreach (self::JSON_FIELDS as $field) {
                $row[$field] = $row[$field] === null ? null : json_decode($row[$field], flags: JSON_THROW_ON_ERROR);
            }
            foreach (self::BOOLEAN_FIELDS as $field) {
                $row[$field] = (bool) $row[$field];
            }
            $row['user'] = $row['user_id'];
            unset($row['user_id']);
            return response()->json($row);
        });
    }

    public function accounts(Request $request, MemberSession $session, ?string $id = null): JsonResponse|Response
    {
        $user = $session->user();
        abort_unless($user, 401);
        $accounts = DB::table('accounts')->where('user_id', $user->id)
            ->select('id', 'user_id as user', 'provider', 'provider_account_id', 'created_at', 'updated_at',
                'access_token_expired_at', 'refresh_token_expired_at', 'last_connected_at', 'metadata');
        if ($id) {
            $accounts->where('id', $id);
        }
        if ($request->isMethod('DELETE')) {
            abort_unless($id && $accounts->delete(), 404);
            return response()->noContent();
        }
        $rows = $accounts->orderByDesc('created_at')->get()->each(static function ($row) {
            $row->metadata = json_decode($row->metadata, flags: JSON_THROW_ON_ERROR);
        });
        abort_if($id && $rows->isEmpty(), 404);
        return response()->json($id ? $rows->first() : $rows);
    }

    public function milestone(Request $request, MemberSession $session): JsonResponse
    {
        return DB::transaction(function () use ($request, $session) {
            $user = $session->lockedUser();
            abort_unless($user, 401);
            $field = $request->is('*/onboard') ? 'is_onboarded' : 'is_tour_completed';
            $validator = Validator::make($request->all(), [$field => ['boolean']]);
            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }
            DB::table('profiles')->where('user_id', $user->id)->update([$field => $request->boolean($field), 'updated_at' => now()]);
            return response()->json(['message' => 'Updated successfully']);
        });
    }

    public function adminFlag(MemberSession $session): JsonResponse
    {
        $user = $session->user();
        abort_unless($user, 401);
        return response()->json(['is_instance_admin' => DB::table('instance_admins')->whereNull('deleted_at')
            ->where('user_id', $user->id)->where('instance_id', $user::currentInstance())->exists()]);
    }
}
