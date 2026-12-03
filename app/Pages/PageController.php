<?php

namespace App\Pages;

use App\Personal\RecentVisits;
use App\Auth\BrowserIdentity;
use App\Auth\MemberSession;
use App\Collaboration\DocumentCodec;
use App\WorkItems\ProjectAccess;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class PageController
{
    public function browser(Request $request, MemberSession $session): Response
    {
        $user = $session->user();
        if (!$user) {
            return redirect('/?'.http_build_query(['next_path' => $request->getRequestUri()]));
        }
        $access = ProjectAccess::resolve($request);
        $id = $request->route('page');
        $boot = ['screen' => $id ? 'page' : 'pages', 'workspaceSlug' => $request->route('slug'), 'projectId' => $access->project->id,
            'user' => BrowserIdentity::serialize($user), 'locale' => DB::table('profiles')->where('user_id', $user->id)->value('language') ?: 'ja',
            'mayWrite' => $access->project->role >= 15];
        if ($id) {
            $boot['pageId'] = $id;
            $boot['mayWrite'] = ProjectPages::editable($access, ProjectPages::one($access, $id));
        }
        return response()->view('surface', ['surface' => 'web', 'boot' => $boot], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function index(Request $request): Response
    {
        $access = ProjectAccess::resolve($request);
        $order = $request->query('order_by', '-created_at');
        $column = is_string($order) ? ltrim($order, '-') : '';
        if (!in_array($column, ['name', 'created_at', 'updated_at', 'sort_order'], true)) {
            $order = '-created_at';
            $column = 'created_at';
        }
        $search = $request->query('q', '');
        abort_unless(is_string($search) && mb_strlen($search) <= 255, 400);
        $match = '%'.addcslashes(mb_strtolower(trim($search)), '%_\\').'%';
        $pages = ProjectPages::visible($access)->when(!$request->boolean('include_nested'), fn ($q) => $q->whereNull('p.parent_id'))
            ->when(trim($search) !== '', fn ($q) => $q->where(fn($fields) =>
                $fields->whereRaw('lower(p.name) LIKE ? ESCAPE ?', [$match,'\\'])
                    ->orWhereRaw('lower(p.description_stripped) LIKE ? ESCAPE ?', [$match,'\\'])))
            ->orderByRaw('is_favorite desc nulls last')
            ->orderBy('p.'.$column, str_starts_with($order, '-') ? 'desc' : 'asc')->orderBy('p.id')->get();
        return response()->json($pages->map(fn ($row) => ProjectPages::resource($access, $row)));
    }

    public function show(Request $request): Response
    {
        $access = ProjectAccess::resolve($request);
        $page = ProjectPages::one($access, $request->route('page'));
        if (!$access->external && !$page->archived_at && $request->boolean('track_visit', true)) {
            RecentVisits::record($access->project->workspace_id, $access->actor, $access->project->id, 'page', $page->id);
        }
        return response()->json(ProjectPages::resource($access, $page));
    }

    public function create(Request $request): Response
    {
        return DB::transaction(function () use ($request): Response {
            $access = ProjectAccess::resolve($request, true);
            abort_if($access->project->role < 15, 403);
            $v = Validator::make($request->all(), ['name' => 'nullable|string|max:255', 'access' => 'integer|in:0,1', 'parent' => 'nullable|uuid', 'sort_order'=>'integer|min:0|max:2147483647',
                'description_binary' => 'nullable|string|max:8388608', 'color' => 'nullable|string|max:255', 'logo_props' => 'array', 'view_props' => 'array']);
            if ($v->fails()) {
                return response()->json($v->errors(), 400);
            }
            $fields = $v->validated();
            if (isset($fields['parent'])) {
                DocumentTree::validateParent($access, $fields['parent'], null, (int)($fields['access'] ?? 0), $access->actor);
            }
            $snapshot = $fields['description_binary'] ?? null;
            $title = $fields['name'] ?? '';
            if ($snapshot !== null) {
                if (!is_executable(config('document.codec'))) {
                    abort(503, 'Install the document codec before creating a page.');
                }
                try {
                    $doc = DocumentCodec::sync($snapshot);
                } catch (DomainException) {
                    abort(422, 'Unsupported document content.');
                }
                $title = $doc->projection->title ?? $title;
                abort_if(mb_strlen($title) > 255, 400);
            } elseif ($request->input('description_html', '<p></p>') !== '<p></p>' || $request->input('description_json')) {
                abort(422, 'A matching binary document is required to preserve this content.');
            }
            $id = (string) Str::uuid();
            $stamp = ['workspace_id' => $access->project->workspace_id, 'created_at' => now(), 'updated_at' => now(),
                'created_by_id' => $access->actor, 'updated_by_id' => $access->actor];
            $html = $doc->projection->html ?? '<p></p>';
            DB::table('pages')->insert($stamp + ['id' => $id, 'name' => $title, 'owned_by_id' => $access->actor,
                'color' => $fields['color'] ?? '', 'access' => $fields['access'] ?? 0, 'parent_id' => $fields['parent'] ?? null,
                'view_props' => json_encode((object) ($fields['view_props'] ?? ['full_width' => false])), 'logo_props' => json_encode((object) ($fields['logo_props'] ?? [])),
                'description_html' => $html, 'description_stripped' => html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'description_json' => json_encode($doc->projection->json ?? (object) [], JSON_THROW_ON_ERROR),
                'is_locked' => false, 'is_global' => false, 'sort_order' => $fields['sort_order'] ?? 65535]);
            if (isset($doc)) {
                $value = DB::connection()->getDriverName() === 'sqlite' ? "CAST(decode(?, 'base64') AS BLOB)" : "decode(?, 'base64')";
                DB::update("update pages set description_binary=$value where id=?", [$doc->snapshot, $id]);
            }
            DB::table('project_pages')->insert($stamp + ['id' => (string) Str::uuid(), 'project_id' => $access->project->id, 'page_id' => $id]);
            return response()->json(ProjectPages::resource($access, ProjectPages::one($access, $id)), 201);
        });
    }

    public function description(Request $request): Response
    {
        $page = ProjectPages::one(ProjectAccess::resolve($request), $request->route('page'));
        return response(base64_decode($page->snapshot ?? ''), 200, ['Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="page_description.bin"', 'Cache-Control' => 'private, no-store']);
    }

    public function change(Request $request): Response
    {
        return DB::transaction(function () use ($request): Response {
            $access = ProjectAccess::resolve($request, true);
            $page = ProjectPages::one($access, $request->route('page'), true);
            $owner = $page->owned_by === $access->actor;
            abort_unless($owner || $access->project->role >= 15, 403);
            $action = $request->route('action');
            if ($action === 'access') {
                abort_unless($owner, 403);
                $level = filter_var($request->input('access'), FILTER_VALIDATE_INT);
                abort_unless(in_array($level, [0, 1], true), 400);
                abort_unless(DocumentTree::canChangeAccess($page, $level), 409, 'Move dependent pages first.');
                $data = ['access' => $level];
            } elseif ($action === 'archive') {
                abort_unless($owner || $access->project->role === 20, 400);
                $date = $request->isMethod('delete') ? null : now();
                ProjectPages::archive($access, $page, $date);
                return $date ? response()->json(['archived_at' => $date->toISOString()]) : response()->noContent();
            } elseif ($action === 'lock') {
                abort_if($request->isMethod('delete') && !$owner && $access->project->role < 20, 403);
                $data = ['is_locked' => !$request->isMethod('delete')];
            } elseif ($request->isMethod('delete')) {
                abort_unless($owner || $access->project->role === 20, 403);
                abort_unless($page->archived_at, 400);
                DB::table('pages')->where('workspace_id', $page->workspace)->where('parent_id', $page->id)
                    ->whereIn('id', DB::table('project_pages')->select('page_id')->where('project_id', $access->project->id)
                        ->where('workspace_id', $page->workspace)->whereNull('deleted_at'))->update(['parent_id' => null]);
                $data = ['deleted_at' => now()];
            } else {
                abort_unless(ProjectPages::editable($access, $page), 403);
                $validator = Validator::make($request->all(), ['name' => 'string|max:255', 'color' => 'string|max:255',
                    'view_props' => 'array', 'logo_props' => 'array', 'parent'=>'nullable|uuid', 'sort_order'=>'integer|min:0|max:2147483647']);
                if ($validator->fails()) {
                    return response()->json($validator->errors(), 400);
                }
                $data = $validator->validated();
                if (array_diff_key($request->except('_token', 'csrfmiddlewaretoken'), $data)) {
                    abort(400, 'Unsupported page fields.');
                }
                if (array_key_exists('parent', $data)) {
                    if ($data['parent']) DocumentTree::validateParent($access, $data['parent'], $page->id, (int)$page->access, $page->owned_by);
                    $data['parent_id']=$data['parent'];
                    unset($data['parent']);
                }
                // Binary-backed titles are edited through collaboration so the Yjs and HTML views agree.
                if (isset($data['name']) && $data['name'] !== $page->name && $page->snapshot) {
                    abort(409, 'Update the document title through the editor.');
                }
                foreach (['view_props', 'logo_props'] as $key) {
                    if (isset($data[$key])) {
                        $data[$key] = json_encode((object) $data[$key], JSON_THROW_ON_ERROR);
                    }
                }
            }
            DB::table('pages')->where('id', $page->id)->update($data + ['updated_at' => now(), 'updated_by_id' => $access->actor]);
            return $action || $request->isMethod('delete') ? response()->noContent()
                : response()->json(ProjectPages::resource($access, ProjectPages::one($access, $page->id)));
        });
    }

    public function versions(Request $request): Response
    {
        $access = ProjectAccess::resolve($request);
        $page = ProjectPages::one($access, $request->route('page'));
        $query = DB::table('page_versions')->where('page_id', $page->id)->where('workspace_id', $page->workspace)
            ->whereNull('deleted_at')->select('id', 'last_saved_at', 'owned_by_id as owned_by', 'page_id as page',
                'workspace_id as workspace', 'created_at', 'updated_at', 'created_by_id as created_by', 'updated_by_id as updated_by');
        if ($id = $request->route('version')) {
            $version = $query->where('id', $id)->addSelect('description_json', 'description_html')
                ->selectRaw("encode(description_binary, 'base64') as description_binary")->first() ?? abort(404);
            $version->description_json = json_decode($version->description_json);
            $version->canRestore = false;
            if ($version->description_binary && ProjectPages::editable($access, $page)) {
                try {
                    $doc = DocumentCodec::sync(str_replace("\n", '', $version->description_binary));
                    $version->canRestore = $version->description_html === $doc->projection->html && $version->description_json == $doc->projection->json;
                } catch (DomainException) {
                    // Older versions can still be previewed even when their format is unsupported.
                }
            }
            return response()->json($version);
        }
        return response()->json($query->orderByDesc('last_saved_at')->orderByDesc('created_at')->orderByDesc('id')->get());
    }
}
