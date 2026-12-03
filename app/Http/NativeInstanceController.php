<?php

namespace App\Http;

use App\Auth\AuthenticationRate;
use App\Auth\BrowserIdentity;
use App\Auth\CreateAccount;
use App\Auth\DjangoPassword;
use App\Auth\PasswordStrength;
use App\Auth\PlaneUser;
use App\Instance\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class NativeInstanceController
{
    public function show(): JsonResponse
    {
        $instance = DB::table('instances')->whereNull('deleted_at')->latest('created_at')->first([
            'id', 'created_at', 'updated_at', 'deleted_at', 'created_by_id as created_by', 'updated_by_id as updated_by',
            'instance_name', 'whitelist_emails', 'instance_id', 'current_version', 'latest_version', 'edition', 'domain',
            'last_checked_at', 'namespace', 'is_telemetry_enabled', 'is_support_required', 'is_setup_done',
            'is_signup_screen_visited', 'is_verified', 'is_test', 'is_current_version_deprecated',
        ]);
        if (!$instance) {
            return response()->json(['is_activated' => false, 'is_setup_done' => false]);
        }
        foreach (['is_telemetry_enabled', 'is_support_required', 'is_setup_done', 'is_signup_screen_visited',
            'is_verified', 'is_test', 'is_current_version_deprecated'] as $field) {
            $instance->$field = (bool) $instance->$field;
        }
        $instance->workspaces_exist = DB::table('workspaces')->whereNull('deleted_at')->exists();
        $values = Settings::read(config('instance.flags'));
        $flags = [
            'enable_signup' => 'ENABLE_SIGNUP', 'is_workspace_creation_disabled' => 'DISABLE_WORKSPACE_CREATION',
            'is_google_enabled' => 'IS_GOOGLE_ENABLED', 'is_github_enabled' => 'IS_GITHUB_ENABLED',
            'is_gitlab_enabled' => 'IS_GITLAB_ENABLED', 'is_gitea_enabled' => 'IS_GITEA_ENABLED',
            'is_magic_login_enabled' => 'ENABLE_MAGIC_LINK_LOGIN', 'is_email_password_enabled' => 'ENABLE_EMAIL_PASSWORD',
        ];
        $public = array_map(static fn (string $key): bool => (string) $values[$key] === '1', $flags);
        return response()->json(['instance' => $instance, 'config' => $public + [
            'github_app_name' => (string) $values['GITHUB_APP_NAME'], 'slack_client_id' => $values['SLACK_CLIENT_ID'],
            'has_unsplash_configured' => (bool) $values['UNSPLASH_ACCESS_KEY'], 'has_llm_configured' => (bool) $values['LLM_API_KEY'],
            'is_smtp_configured' => (bool) $values['EMAIL_HOST'], 'file_size_limit' => config('instance.file_size_limit'),
            'admin_base_url' => config('plane.admin_url'), 'space_base_url' => config('plane.space_url'),
            'app_base_url' => config('plane.web_url'), 'instance_changelog_url' => config('instance.changelog_url'), 'is_self_managed' => true,
        ]]);
    }

    public function rename(Request $request, AdminSessionController $admin): JsonResponse
    {
        abort_unless($admin->authenticatedAdmin($request->session()), 403);
        $name = $request->input('instance_name');
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 255) {
            return response()->json(['instance_name' => ['A name of up to 255 characters is required.']], 400);
        }
        DB::table('instances')->where('id', PlaneUser::currentInstance())->update(['instance_name' => trim($name), 'updated_at' => now()]);
        return response()->json($this->show()->getData(true)['instance']);
    }

    public function visited(): \Illuminate\Http\Response|JsonResponse
    {
        $id = PlaneUser::currentInstance();
        if (!$id) {
            return response()->json(['error' => 'Instance is not configured'], 400);
        }
        DB::table('instances')->where('id', $id)->update(['is_signup_screen_visited' => true, 'updated_at' => now()]);
        return response()->noContent();
    }

    public function session(Request $request, AdminSessionController $admin): JsonResponse
    {
        $user = $admin->authenticatedAdmin($request->session());
        return response()->json($user ? ['is_authenticated' => true, 'user' => BrowserIdentity::serialize($user, true)]
            : ['is_authenticated' => false], headers: ['Cache-Control' => 'no-store']);
    }

    public function changeAdmin(Request $request, AdminSessionController $admin): \Symfony\Component\HttpFoundation\Response
    {
        return DB::transaction(function() use($request,$admin){
            $instance=PlaneUser::currentInstance();
            abort_unless($instance,403);
            DB::table('instances')->where('id',$instance)->lockForUpdate()->firstOrFail();
            $actor=$admin->authenticatedAdmin($request->session())??abort(403);
            $admins=DB::table('instance_admins')->where('instance_id',$instance)->whereNull('deleted_at');
            $role=(clone $admins)->where('user_id',$actor->id)->value('role');
            if($request->isMethod('DELETE')){
                $target=(clone $admins)->where('id',$request->route('id'))->firstOrFail();
                abort_if($target->role>$role,403);
                abort_if((clone $admins)->where('role','>=',15)->where('id','!=',$target->id)->doesntExist(),409,'Keep at least one instance administrator.');
                (clone $admins)->where('id',$target->id)->update(['deleted_at'=>now(),'updated_at'=>now(),'updated_by_id'=>$actor->id]);
                return response()->noContent();
            }
            $input=$request->validate(['email'=>'required|email','role'=>'sometimes|integer|in:5,15,20']);
            $level=(int)($input['role']??20);
            abort_if($level>$role,403);
            $user=PlaneUser::whereRaw('lower(email)=?',[mb_strtolower(trim($input['email']))])->where('is_active',true)->where('is_bot',false)->firstOrFail();
            abort_if((clone $admins)->where('user_id',$user->id)->exists(),409);
            $id=(string)Str::uuid();
            DB::table('instance_admins')->insert(['id'=>$id,'instance_id'=>$instance,'user_id'=>$user->id,'role'=>$level,'is_verified'=>true,
                'created_at'=>now(),'updated_at'=>now(),'created_by_id'=>$actor->id,'updated_by_id'=>$actor->id]);
            return response()->json(['id'=>$id,'user'=>$user->id,'instance'=>$instance,'role'=>$level,'is_verified'=>true],201);
        },3);
    }

    public function admins(Request $request, AdminSessionController $admin): JsonResponse
    {
        abort_unless($admin->authenticatedAdmin($request->session()), 403);
        $records = DB::table('instance_admins')->where('instance_id', PlaneUser::currentInstance())->whereNull('deleted_at')
            ->orderBy('created_at')->get(['id', 'instance_id as instance', 'user_id as user', 'role', 'is_verified', 'created_at', 'updated_at']);
        $users = PlaneUser::whereIn('id', $records->pluck('user'))->get()->keyBy('id');
        return response()->json($records->map(function ($record) use ($users) {
            $account = $users->get($record->user);
            $record->is_verified = (bool) $record->is_verified;
            $record->user_detail = $account ? array_intersect_key(BrowserIdentity::serialize($account), array_flip([
                'id', 'first_name', 'last_name', 'avatar', 'avatar_url', 'is_bot', 'display_name', 'email', 'last_login_medium',
            ])) : null;
            return $record;
        }));
    }

    public function me(Request $request, AdminSessionController $admin): JsonResponse
    {
        $user = $admin->authenticatedAdmin($request->session());
        abort_unless($user, 401);
        return response()->json(BrowserIdentity::serialize($user, true), headers: ['Cache-Control' => 'no-store']);
    }

    public function setup(Request $request): RedirectResponse
    {
        $error = static fn (int $code, string $message): RedirectResponse => redirect()->away(config('plane.admin_url').'?'.http_build_query([
            'error_code' => $code, 'error_message' => $message,
        ]));
        if (AuthenticationRate::exceeded($request, 'admin-sign-in')) {
            return $error(5900, 'RATE_LIMIT_EXCEEDED');
        }
        $instance = DB::table('instances')->whereNull('deleted_at')->latest('created_at')->first();
        if (!$instance) {
            return $error(5000, 'INSTANCE_NOT_CONFIGURED');
        }
        if ($instance->is_setup_done || DB::table('instance_admins')->whereNull('deleted_at')->exists()) {
            return $error(5150, 'ADMIN_ALREADY_EXIST');
        }
        $email = $request->input('email');
        $password = $request->input('password');
        $first = $request->input('first_name');
        $last = $request->input('last_name') ?? '';
        $company = $request->input('company_name') ?? '';
        if (!is_string($email) || !is_string($password) || !is_string($first) || !is_string($last) || !is_string($company)
            || $email === '' || $password === '' || $first === '' || max(mb_strlen($first), mb_strlen($last), mb_strlen($company)) > 255) {
            return $error(5155, 'REQUIRED_ADMIN_EMAIL_PASSWORD_FIRST_NAME');
        }
        $email = mb_strtolower(trim($email));
        if (mb_strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $error(5160, 'INVALID_ADMIN_EMAIL');
        }
        if (!PasswordStrength::accepts($password)) {
            return $error(5021, 'PASSWORD_TOO_WEAK');
        }
        $verifier = DjangoPassword::encode($password);
        return DB::transaction(function () use ($instance, $email, $verifier, $first, $last, $company, $request, $error): RedirectResponse {
            $locked = DB::table('instances')->where('id', $instance->id)->whereNull('deleted_at')->lockForUpdate()->first();
            if (!$locked || $locked->is_setup_done || DB::table('instance_admins')->whereNull('deleted_at')->exists()) {
                return $error(5150, 'ADMIN_ALREADY_EXIST');
            }
            if (PlaneUser::where('email', $email)->exists()) {
                return $error(5180, 'ADMIN_USER_ALREADY_EXIST');
            }
            $user = CreateAccount::withPassword($email, $verifier, $first, $last, $company);
            $now = now();
            $user->forceFill(['last_login' => $now, 'last_login_time' => $now, 'last_login_ip' => $request->ip(),
                'last_login_uagent' => $request->userAgent() ?? '', 'token_updated_at' => $now, 'token' => bin2hex(random_bytes(32))])->save();
            DB::table('instance_admins')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'instance_id' => $instance->id,
                'role' => 20, 'is_verified' => false, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('instances')->where('id', $instance->id)->update(['is_setup_done' => true, 'instance_name' => $company, 'updated_at' => $now]);
            Auth::guard('admin')->login($user);
            $request->session()->put('admin_expires_at', $now->timestamp + config('plane.session_age'));
            return redirect()->away(config('plane.admin_url').'general/');
        });
    }
}
