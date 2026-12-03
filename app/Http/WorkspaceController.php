<?php

namespace App\Http;

use App\Auth\MemberSession;
use App\Auth\PlaneUser;
use App\Instance\Settings;
use App\Jobs\SeedWorkspace;
use Illuminate\Support\Facades\Queue;
use App\Workspaces\Workspaces;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class WorkspaceController
{
    public function settings(string $slug, Request $request, MemberSession $session): JsonResponse
    {
        return DB::transaction(function () use ($slug, $request, $session): JsonResponse {
            $writing = !$request->isMethodSafe();
            $actor = $writing ? $session->lockedUser() : $session->user();
            abort_unless($actor, 401);
            $visible = Workspaces::visibleTo($actor)->where('w.slug', $slug);
            $current = ($writing ? (clone $visible)->lockForUpdate() : $visible)->first();
            abort_unless($current, 403);
            if (!$writing) {
                return response()->json(Workspaces::resource($current));
            }
            abort_unless((int) $current->role === 20, 403);
            $rules = ['name' => $this->nameRules('sometimes'), 'timezone' => 'sometimes|timezone:all',
                'background_color' => 'sometimes|string|max:255', 'organization_size' => 'nullable|string|max:20',
                'logo' => 'nullable|url:http,https|max:2048'];
            $input = $request->except('csrfmiddlewaretoken');
            $validator = Validator::make($input, $rules);
            if ($validator->fails() || array_diff_key($input, $rules)) {
                return response()->json(['error' => 'Invalid workspace settings.', 'fields' => $validator->errors()], 400);
            }
            if (array_key_exists('logo', $input) && $current->logo_asset_id) {
                return response()->json(['error' => 'Use the workspace asset endpoint to change the uploaded logo.'], 409);
            }
            $changes = $validator->validated();
            if ($changes) {
                DB::table('workspaces')->where('id', $current->id)->update($changes + ['updated_at' => now(), 'updated_by_id' => $actor->id]);
            }
            return response()->json(Workspaces::resource($visible->firstOrFail()));
        });
    }

    public function destroy(string $slug, MemberSession $session): \Illuminate\Http\Response
    {
        return DB::transaction(function () use ($slug, $session) {
            $actor = $session->lockedUser();
            abort_unless($actor, 401);
            $team = Workspaces::visibleTo($actor)->where('w.slug', $slug)->lockForUpdate()->first();
            abort_unless($team && (int) $team->role === 20, 403);
            $retired = now()->format('Y-m-d H:i:s.uP');
            $audit = ['deleted_at' => $retired, 'updated_at' => $retired, 'updated_by_id' => $actor->id];
            $projects = DB::table('projects')->where('workspace_id', $team->id)->whereNull('deleted_at');
            foreach ((clone $projects)->lockForUpdate()->pluck('id') as $project) {
                \App\Workspaces\Projects::retireChildren($team->id, $project, $retired);
            }
            $projects->update($audit);
            foreach (['file_assets', 'webhooks', 'workspace_members', 'workspace_member_invites', 'deploy_boards'] as $table) {
                DB::table($table)->where('workspace_id', $team->id)->whereNull('deleted_at')->update($audit);
            }
            DB::table('profiles')->where('last_workspace_id', $team->id)->update(['last_workspace_id' => null]);
            DB::table('workspaces')->where('id', $team->id)->update($audit);
            return response()->noContent();
        }, 3);
    }

    public function index(MemberSession $session): JsonResponse
    {
        $user = $session->user();
        abort_unless($user, 401);
        $rows = Workspaces::visibleTo($user)->orderByDesc('w.created_at')->get();
        return response()->json($rows->map(Workspaces::resource(...)));
    }

    public function store(Request $request, MemberSession $session): JsonResponse
    {
        return DB::transaction(function () use ($session, $request): JsonResponse {
            $owner = $session->lockedUser();
            abort_unless($owner, 401);
            $flag = Settings::read(['DISABLE_WORKSPACE_CREATION' => config('instance.flags.DISABLE_WORKSPACE_CREATION')]);
            if ((string) $flag['DISABLE_WORKSPACE_CREATION'] === '1') {
                return response()->json(['error' => 'Workspace creation is not allowed'], 403);
            }
            return $this->create($owner, $request, false);
        });
    }

    public function adminIndex(Request $request, AdminSessionController $admin): JsonResponse
    {
        abort_unless($admin->authenticatedAdmin($request->session()), 403);
        $limit = filter_var($request->query('per_page', 10), FILTER_VALIDATE_INT);
        $cursor = $request->query('cursor', $limit.':0:0');
        if (!$limit || $limit < 1 || $limit > 10 || !is_string($cursor)
            || !preg_match('/^(\d+):(\d+):[01]$/D', $cursor, $parts) || (int) $parts[1] > 10
            || filter_var($parts[2], FILTER_VALIDATE_INT) === false || (int) $parts[2] > intdiv(PHP_INT_MAX, $limit) - 1) {
            return response()->json(['detail' => 'Invalid pagination parameter.'], 400);
        }
        $page = (int) $parts[2];
        $query = DB::table('workspaces as w')->join('users as u', 'u.id', '=', 'w.owner_id')->whereNull('w.deleted_at');
        $search = $request->query('search');
        if (is_string($search) && $search !== '') {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("lower(w.name) like lower(?) escape '!'", [$pattern]);
        }
        $count = (clone $query)->count();
        $rows = $query->select('w.*', 'u.email', 'u.first_name', 'u.last_name')
            ->selectSub(DB::table('projects')->whereColumn('workspace_id', 'w.id')->whereNull('deleted_at')->selectRaw('NULLIF(count(*), 0)'), 'total_projects')
            ->selectSub(DB::table('workspace_members as m')->join('users as member', 'member.id', '=', 'm.member_id')
                ->whereColumn('m.workspace_id', 'w.id')->whereNull('m.deleted_at')->where('m.is_active', true)
                ->where('member.is_bot', false)->selectRaw('NULLIF(count(*), 0)'), 'total_members')
            ->orderByDesc('w.created_at')->orderBy('w.id')->offset($page * $limit)->limit($limit)->get();
        $results = $rows->map(static function (object $row): array {
            $owner = ['id' => $row->owner_id, 'email' => $row->email, 'first_name' => $row->first_name, 'last_name' => $row->last_name];
            unset($row->email, $row->first_name, $row->last_name);
            return ['owner' => $owner] + Workspaces::resource($row);
        });
        return response()->json([
            'grouped_by' => null, 'sub_grouped_by' => null, 'total_count' => $count, 'total_results' => $count,
            'next_cursor' => $limit.':'.($page + 1).':0', 'prev_cursor' => $limit.':'.($page - 1).':1',
            'next_page_results' => ($page + 1) * $limit < $count, 'prev_page_results' => $page > 0,
            'count' => $rows->count(), 'total_pages' => (int) ceil($count / $limit), 'extra_stats' => null, 'results' => $results,
        ]);
    }

    public function adminStore(Request $request, AdminSessionController $admin): JsonResponse
    {
        $owner = $admin->authenticatedAdmin($request->session());
        abort_unless($owner, 403);
        return DB::transaction(fn () => $this->create($owner, $request, true));
    }

    public function available(Request $request, AdminSessionController $admin): JsonResponse
    {
        abort_unless($admin->authenticatedAdmin($request->session()), 403);
        return $this->slugStatus($request);
    }

    public function memberAvailable(Request $request,MemberSession $session):JsonResponse
    {
        abort_unless($session->user(),401);
        return $this->slugStatus($request);
    }

    private function slugStatus(Request $request):JsonResponse
    {
        $slug = $request->query('slug');
        if (!is_string($slug) || $slug === '') {
            return response()->json(['error' => 'Workspace Slug is required'], 400);
        }
        $exists = DB::table('workspaces')->whereNull('deleted_at')->whereRaw('lower(slug) = ?', [mb_strtolower($slug)])->exists();
        return response()->json(['status' => !$exists && !in_array($slug, Workspaces::RESERVED, true)]);
    }

    private function create(PlaneUser $owner, Request $request, bool $admin): JsonResponse
    {
        $validation = Validator::make($request->all(), [
            'name' => $this->nameRules('required'),
            'slug' => ['required', 'string', 'max:48', 'regex:/^[a-zA-Z0-9_-]+$/D', Rule::notIn(Workspaces::RESERVED)],
            'timezone' => ['sometimes', 'timezone:all'], 'organization_size' => ['nullable', 'string', 'max:20'],
            'company_role' => ['nullable', 'string'], 'background_color' => ['sometimes', 'string', 'max:255'],
        ]);
        if ($validation->fails()) {
            return response()->json($validation->errors(), 400);
        }
        $input = $validation->validated();
        if ($admin && DB::table('workspaces')->whereNull('deleted_at')->whereRaw('lower(slug) = ?', [mb_strtolower($input['slug'])])->exists()) {
            return response()->json(['slug' => ['Slug is already in use']], 400);
        }
        try {
            $row = DB::transaction(fn () => Workspaces::create($owner, $input));
        } catch (UniqueConstraintViolationException) {
            return response()->json(['slug' => 'The workspace with the slug already exists'], 409);
        }
        $data = Workspaces::resource($row);
        if ($admin) {
            $data['owner'] = $owner->only(['id', 'email', 'first_name', 'last_name']);
            unset($data['role'], $data['total_members']);
        } else {
            Queue::connection('database')->pushOn('domain', new SeedWorkspace($row->id));
        }
        return response()->json($data, 201);
    }

    private function nameRules(string $presence): array
    {
        return [$presence, 'filled', 'string', 'max:80', 'regex:/[\p{L}\p{N}]/u', 'not_regex:~https?://|www\.|\b(?:[\w-]+\.)+[a-z]{2,6}\b|\b(?:\d{1,3}\.){3}\d{1,3}\b~i'];
    }
}
