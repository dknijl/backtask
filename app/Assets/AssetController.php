<?php

namespace App\Assets;

use App\Auth\MemberSession;
use App\Space\PublicCommentImages;
use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemRead;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class AssetController
{
    private const IMAGES = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'image/gif'];

    public function attachments(Request $request): Response
    {
        $access = ProjectAccess::resolve($request);
        $issue = WorkItemRead::conversationIssue($access, $request->route('issue'));
        $assets = DB::table('file_assets')->where('project_id', $access->project->id)->where('workspace_id', $access->project->workspace_id)
            ->where('issue_id', $issue->id)->where('entity_type', 'ISSUE_ATTACHMENT')
            ->when(!$request->routeIs('assets.legacy.issue.list'),fn($q)=>$q->where('is_uploaded', true))
            ->where('is_deleted', false)->whereNull('deleted_at')->orderByDesc('created_at')->get();
        if ($request->routeIs('assets.legacy.issue.list')) {
            $legacy=app(LegacyFileAssets::class);
            return response()->json($assets->map(fn($row)=>$legacy->resource($row,$request->route('slug'))));
        }
        return response()->json($assets->map(fn ($row) => $this->attachment($request, $row) + ['mayDelete' => $access->actor===$row->created_by_id ||
            ($access->project->workspace_role!==5 && ($access->project->role===20 || $access->project->workspace_role===20))]));
    }

    private function attachment(Request $request, object $row): array
    {
        $data = (array) $row;
        foreach (['created_by', 'updated_by', 'workspace', 'project', 'issue', 'page', 'comment', 'user', 'draft_issue'] as $key) {
            $data[$key] = $data[$key.'_id'];
            unset($data[$key.'_id']);
        }
        $data['attributes'] = json_decode($row->attributes);
        $data['storage_metadata'] = json_decode($row->storage_metadata ?? 'null');
        $data['asset_url'] = route('assets.attachments.read', ['slug' => $request->route('slug'), 'project' => $row->project_id,
            'issue' => $row->issue_id, 'asset' => $row->id], false).'/';
        if ($request->routeIs('external.*')) {
            $data['asset_url']=route('external.assets.issue.read',['slug'=>$request->route('slug'),'project'=>$row->project_id,'issue'=>$row->issue_id,'asset'=>$row->id],false).'/';
            $data['asset']=$row->is_uploaded?url(ExternalAssetRead::signedUrl($request,$row->id,false)):$data['asset_url'];
        }
        return $data;
    }

    public function create(Request $request): Response
    {
        return DB::transaction(function () use ($request): Response {
            $actor = AssetPolicy::actor($request,true);
            $external = $request->routeIs('external.*');
            $generic = $request->routeIs('external.assets.generic.create');
            $issueId = $request->route('issue');
            $entity = ($issueId || $generic) ? 'ISSUE_ATTACHMENT' : $request->input('entity_type');
            $mime = $request->input('type', 'image/jpeg');
            $size = filter_var($request->input('size', config('instance.file_size_limit')), FILTER_VALIDATE_INT);
            $inputName = $request->input('name', 'unnamed');
            $attachedToPage = $entity === 'PAGE_DESCRIPTION' && $request->routeIs('assets.project.create') && Str::isUuid($request->input('entity_identifier'));
            if ($external && ($issueId || $generic)) {
                abort_unless($request->filled('name') && $request->filled('type'),400);
            }
            $allowedTypes = $entity === 'ISSUE_ATTACHMENT' || $attachedToPage ? config('attachment_types') : self::IMAGES;
            abort_unless(is_string($inputName) && is_string($entity) && in_array($mime, $allowedTypes, true) && $size > 0, 400);
            $size = min((int) config('instance.file_size_limit'), $size);
            $name = self::fileName($inputName);
            $key = Str::random(32).'-'.$name;
            $scope = [];
            $publicAnchor = $request->routeIs('space.assets.create') ? $request->route('anchor') : null;
            if ($publicAnchor !== null) {
                $scope = PublicCommentImages::grant($publicAnchor, $actor, $entity, $request->input('entity_identifier'));
                $key = $scope['workspace_id'].'/'.$key;
            } elseif ($request->routeIs('assets.user.create','external.assets.user.*')) {
                abort_unless(in_array($entity, AssetPolicy::PROFILE, true), 400);
                $scope['user_id'] = $actor;
            } else {
                $workspace = AssetPolicy::membership($actor, $request->route('slug'), null, true);
                $scope['workspace_id'] = $workspace->id;
                abort_if($request->attributes->get('key_workspace') && $request->attributes->get('key_workspace')!==$workspace->id,403);
                $project = $generic ? $request->input('project_id') : $request->route('project');
                if ($generic) {
                    abort_unless(is_string($project) && Str::isUuid($project),400);
                    abort_unless(DB::table('projects')->where('workspace_id',$workspace->id)->where('id',$project)->whereNull('deleted_at')->exists(),404);
                    ProjectAccess::resolve($request,true,projectId:$project);
                }
                $target = $issueId ?? $request->input('entity_identifier');
                if ($entity === 'WORKSPACE_LOGO') {
                    abort_if($project !== null, 400);
                } else {
                    abort_unless($target === null || $target === '' || (is_string($target) && Str::isUuid($target)), 400);
                    if ($entity === 'PROJECT_COVER') {
                        abort_if($project && $target && $target !== $project, 400);
                        $project ??= $target ?: null;
                    } else {
                        $field = AssetPolicy::TARGETS[$entity] ?? abort(400);
                        abort_if($entity === 'ISSUE_ATTACHMENT' && (!$project || (!$target && !$generic && !$request->routeIs('assets.project.create'))), 400);
                        $scope[$field] = $target ?: null;
                    }
                    $scope['project_id'] = $project;
                }
                $candidate = (object) ($scope + ['entity_type' => $entity, 'created_by_id' => $actor]);
                abort_unless(AssetPolicy::allowed($candidate, $actor, $workspace, true), 403);
                $key = $scope['workspace_id'].'/'.$key;
            }
            if ($external && ($issueId || $generic)) {
                $ids=$request->validate(['external_id'=>'nullable|string|max:255','external_source'=>'nullable|string|max:255']);
                if (!empty($ids['external_id']) && !empty($ids['external_source'])) {
                    $prior=DB::table('file_assets')->where('workspace_id',$workspace->id)->where('project_id',$project)
                        ->when($issueId,fn($q)=>$q->where('issue_id',$issueId))->where($ids)->where('is_deleted',false)->whereNull('deleted_at')->first();
                    if ($prior) {
                        abort_unless(AssetPolicy::allowed($prior,$actor,$workspace,false),403);
                        return response()->json($generic ? ['message'=>'Asset with same external id and source already exists','asset_id'=>$prior->id,
                            'asset_url'=>route('external.assets.generic.read',['slug'=>$request->route('slug'),'asset'=>$prior->id],false).'/']
                            : ['error'=>'Issue with the same external id and external source already exists','id'=>$prior->id],409);
                    }
                }
                $scope+=$ids;
            }
            $id = (string) Str::uuid();
            DB::table('file_assets')->insert($scope + ['id' => $id, 'asset' => $key, 'created_by_id' => $actor,
                'entity_type' => $entity, 'created_at' => now(), 'updated_at' => now(), 'is_deleted' => false,
                'is_archived' => false, 'is_uploaded' => false, 'size' => $size,
                'attributes' => json_encode(['name' => $name, 'type' => $mime, 'size' => $size], JSON_THROW_ON_ERROR)]);
            $url = match (true) {
                $generic => route('external.assets.generic.read',['slug'=>$request->route('slug'),'asset'=>$id],false),
                $publicAnchor !== null => route('space.asset', ['anchor' => $publicAnchor, 'asset' => $id], false),
                in_array($entity, AssetPolicy::PUBLIC_IMAGES, true) => route('assets.static', ['asset' => $id], false),
                isset($scope['project_id']) => route('assets.project.read', ['slug' => $request->route('slug'), 'project' => $scope['project_id'], 'asset' => $id], false),
                default => route('assets.workspace.read', ['slug' => $request->route('slug'), 'asset' => $id], false),
            };
            $body = ['asset_id' => $id, 'asset_url' => rtrim($url, '/').'/',
                'upload_data' => ['url' => URL::temporarySignedRoute('assets.upload', now()->addMinutes(10), array_filter(['asset' => $id, 'anchor' => $publicAnchor,'keyId'=>$request->attributes->get('key_id')])), 'fields' => ['key' => $key]]];
            if ($entity === 'ISSUE_ATTACHMENT' && !$generic && !empty($scope['issue_id'])) {
                $body['attachment'] = $this->attachment($request, DB::table('file_assets')->find($id));
                $body['asset_url'] = $body['attachment']['asset_url'];
            }
            return response()->json($body);
        });
    }

    public static function fileName(string $name): string
    {
        return mb_strcut(preg_replace('/[\x00-\x1F\x7F]/u', '', basename(str_replace('\\', '/', $name))), 0, 240) ?: 'unnamed';
    }

    public function upload(Request $request, string $asset): Response
    {
        $file = $request->file('file');
        abort_unless($file && $file->isValid(), 400);
        return DB::transaction(static function () use ($request, $asset, $file): Response {
            $row = DB::table('file_assets')->where('id', $asset)->whereNull('deleted_at')->where('is_deleted', false)->lockForUpdate()->first() ?? abort(404);
            abort_unless(!$row->is_uploaded && $request->input('key') === $row->asset, 409);
            if ($id=$request->query('keyId')) {
                $token=\App\WorkItems\AuthenticateApiKey::activeTokens()->where('k.id',$id)->where('k.user_id',$row->created_by_id)->first()??abort(403);
                abort_if($token->workspace_id && $row->workspace_id && $token->workspace_id!==$row->workspace_id,403);
            }
            if ($anchor = $request->query('anchor')) {
                abort_unless(DB::table('users')->where('id', $row->created_by_id)->where('is_active', true)->sharedLock()->first(['id']), 403);
                PublicCommentImages::owned($anchor, $row, $row->created_by_id);
            } else {
                AssetPolicy::upload($row);
            }
            $attributes = json_decode($row->attributes);
            abort_if($file->getSize() > $row->size, 413);
            $type = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getPathname());
            // Protected attachments are always downloaded. Embedded images also need a matching file signature.
            $pageFile = $row->entity_type === 'PAGE_DESCRIPTION' && $row->page_id !== null;
            if ((!$pageFile && $row->entity_type !== 'ISSUE_ATTACHMENT') || in_array($attributes->type, self::IMAGES, true)) {
                abort_unless(in_array($type, self::IMAGES, true) && $type === ($attributes->type === 'image/jpg' ? 'image/jpeg' : $attributes->type), 415);
            }
            if ($pageFile && !in_array($attributes->type,self::IMAGES,true)) {
                $text = $type === 'text/plain' && in_array($attributes->type,['text/markdown','text/csv'],true);
                abort_unless($attributes->type === 'application/octet-stream' || $type === $attributes->type || $text,415);
            }
            $digest = hash_file('sha256', $file->getPathname());
            $stored = json_decode($row->storage_metadata ?? '{}', true);
            if (isset($stored['sha256'])) {
                abort_unless($stored['sha256'] === $digest, 409);
                if (Storage::disk('assets')->exists($row->asset)) {
                    return response()->noContent();
                }
            }
            $stream = fopen($file->getPathname(), 'rb');
            try {
                Storage::disk('assets')->put($row->asset, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            DB::table('file_assets')->where('id', $asset)->update(['storage_metadata' => json_encode([
                'sha256' => $digest, 'ContentType' => $type, 'ContentLength' => $file->getSize(),
            ], JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            return response()->noContent();
        });
    }

    public function update(Request $request): Response
    {
        return DB::transaction(static function () use ($request): Response {
            $asset = DB::table('file_assets')->where('id', $request->route('asset'))->whereNull('deleted_at')->where('is_deleted', false)->lockForUpdate()->first() ?? abort(404);
            if ($request->routeIs('space.assets.update')) {
                $actor = app(MemberSession::class)->lockedUser() ?? abort(401);
                PublicCommentImages::owned($request->route('anchor'), $asset, $actor->id);
            } else {
                AssetPolicy::visible($request, $asset, true);
            }
            $deleting = $request->isMethod('delete');
            if ($deleting && $request->boolean('unbound')) abort_unless(!$asset->issue_id && !$asset->draft_issue_id && $asset->created_by_id===AssetPolicy::actor($request,true),409);
            if (!$deleting) {
                abort_unless(Storage::disk('assets')->exists($asset->asset), 409);
            }
            if (in_array($asset->entity_type, AssetPolicy::PUBLIC_IMAGES, true)) {
                if ($deleting || !$request->routeIs('external.*')) self::linkImage($asset, $deleting);
            }
            $changes = $deleting ? ['is_deleted' => true, 'deleted_at' => now()] : ['is_uploaded' => true, 'updated_at' => now()];
            if (!$deleting && $request->has('attributes')) {
                $attributes = $request->input('attributes');
                abort_unless(is_array($attributes), 400);
                $original = json_decode($asset->attributes, true, flags: JSON_THROW_ON_ERROR);
                if (array_key_exists('name', $attributes)) {
                    abort_unless(is_string($attributes['name']), 400);
                    $attributes['name'] = self::fileName($attributes['name']);
                }
                // Keep the media type and size established for this upload.
                unset($attributes['type'], $attributes['size']);
                $changes['attributes'] = json_encode(array_replace($original, $attributes), JSON_THROW_ON_ERROR);
            }
            DB::table('file_assets')->where('id', $asset->id)->update($changes);
            if (!$deleting && $asset->entity_type === 'ISSUE_ATTACHMENT' && $asset->issue_id) {
                \App\AttachmentSearch\IndexAttachment::enqueue('issue',$asset->id,$request->has('attributes.name'));
            }
            if (!$deleting && $asset->entity_type === 'PAGE_DESCRIPTION' && $asset->page_id) {
                \App\AttachmentSearch\IndexAttachment::enqueue('document',$asset->id,$request->has('attributes.name'));
            }
            if ($asset->entity_type === 'ISSUE_ATTACHMENT' && $asset->issue_id && ($deleting || !$asset->is_uploaded)) {
                self::attachmentActivity($asset,AssetPolicy::actor($request,true),$deleting);
            }
            return response()->noContent();
        }, 3);
    }

    public static function attachmentActivity(object $asset,string $actor,bool $deleting): void
    {
        $change = $deleting ? ['verb' => 'deleted', 'comment' => 'deleted the attachment']
            : ['verb' => 'created', 'comment' => 'created an attachment', 'new_value' => $asset->asset, 'new_identifier' => $asset->id];
        DB::table('issue_activities')->insert($change + ['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
            'issue_id' => $asset->issue_id, 'project_id' => $asset->project_id, 'workspace_id' => $asset->workspace_id,
            'actor_id' => $actor, 'field' => 'attachment', 'epoch' => now()->timestamp, 'attachments' => '{}']);
    }

    private static function linkImage(object $asset, bool $deleting): void
    {
        [$table, $owner, $column, $legacy] = match ($asset->entity_type) {
            'WORKSPACE_LOGO' => ['workspaces', 'workspace_id', 'logo_asset_id', ['logo' => '']],
            'PROJECT_COVER' => ['projects', 'project_id', 'cover_image_asset_id', ['cover_image' => '']],
            'USER_COVER' => ['users', 'user_id', 'cover_image_asset_id', ['cover_image' => null]],
            'USER_AVATAR' => ['users', 'user_id', 'avatar_asset_id', ['avatar' => '']],
        };
        if (!$asset->$owner) {
            return;
        }
        $parent = DB::table($table)->where('id', $asset->$owner);
        $previous = $parent->lockForUpdate()->value($column);
        if ($deleting) {
            $parent->where($column, $asset->id)->update([$column => null, 'updated_at' => now()]);
            return;
        }
        if ($previous && $previous !== $asset->id) {
            DB::table('file_assets')->where('id', $previous)->where($owner, $asset->$owner)->where('entity_type', $asset->entity_type)
                ->when($asset->workspace_id, fn ($q) => $q->where('workspace_id', $asset->workspace_id))
                ->update(['is_deleted' => true, 'deleted_at' => now()]);
        }
        $parent->update([$column => $asset->id, 'updated_at' => now()] + $legacy);
    }

    public function check(Request $request): Response
    {
        $actor = app(MemberSession::class)->user()?->id ?? abort(401);
        $workspace = AssetPolicy::membership($actor, $request->route('slug'), null, false);
        $asset = DB::table('file_assets')->where('workspace_id', $workspace->id)->where('id', $request->route('asset'))
            ->where('is_deleted', false)->whereNull('deleted_at')->first();
        return response()->json(['exists' => $asset && AssetPolicy::allowed($asset, $actor, $workspace, false)]);
    }

    public function restore(Request $request): Response
    {
        return DB::transaction(static function () use ($request): Response {
            $actor = app(MemberSession::class)->lockedUser()?->id ?? abort(401);
            $workspace = AssetPolicy::membership($actor, $request->route('slug'), null, true);
            $asset = DB::table('file_assets')->where('workspace_id', $workspace->id)->where('id', $request->route('asset'))->lockForUpdate()->first() ?? abort(404);
            abort_unless(AssetPolicy::allowed($asset, $actor, $workspace, true), 403);
            abort_if((json_decode($asset->storage_metadata??'{}',true)['legacy_purge']??false) || ($asset->is_uploaded && !Storage::disk('assets')->exists($asset->asset)),404);
            DB::table('file_assets')->where('id', $asset->id)->update(['is_deleted' => false, 'deleted_at' => null, 'updated_at' => now()]);
            return response()->noContent();
        }, 3);
    }

    public function bindProjectAssets(Request $request): Response
    {
        $ids = $request->input('asset_ids');
        abort_unless(is_array($ids) && array_is_list($ids) && $ids, 400);
        foreach ($ids as $id) {
            abort_unless(is_string($id) && Str::isUuid($id), 400);
        }
        return DB::transaction(static function () use ($request, $ids): Response {
            $access = ProjectAccess::resolve($request, true);
            $workspace = (object) ['id' => $access->project->workspace_id, 'role' => $access->project->workspace_role];
            $assets = DB::table('file_assets')->whereIn('id', $ids)->where('workspace_id', $workspace->id)->where('created_by_id', $access->actor)
                ->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $access->project->id))
                ->where('is_uploaded', true)->where('is_deleted', false)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($assets->count() === count(array_unique($ids)), 404);
            foreach (array_unique($ids) as $id) {
                $asset = $assets[$id];
                $values = ['project_id' => $access->project->id];
                $target = $request->route('entity');
                if ($asset->entity_type === 'PROJECT_COVER') {
                    abort_unless($target === $access->project->id, 400);
                } else {
                    $field = AssetPolicy::TARGETS[$asset->entity_type] ?? abort(400);
                    abort_unless(str_ends_with($asset->entity_type, '_DESCRIPTION') && (!$asset->$field || $asset->$field === $target), 400);
                    $values[$field] = $target;
                }
                $bound = (object) array_replace((array) $asset, $values);
                abort_unless(AssetPolicy::allowed($bound, $access->actor, $workspace, true), 403);
                DB::table('file_assets')->where('id', $asset->id)->update($values + ['updated_at' => now()]);
                if ($asset->entity_type === 'PROJECT_COVER') {
                    self::linkImage($bound, false);
                }
            }
            return response()->noContent();
        }, 3);
    }

    public function read(Request $request): Response
    {
        $asset = DB::table('file_assets')->where('id', $request->route('asset'))->whereNull('deleted_at')
            ->where('is_deleted', false)->where('is_uploaded', true)->first() ?? abort(404);
        AssetPolicy::visible($request, $asset);
        $inline = $request->routeIs('assets.static') || (in_array($asset->entity_type, ['PAGE_DESCRIPTION','COMMENT_DESCRIPTION'], true) && $request->routeIs('assets.project.read'));
        $preview = $request->boolean('preview');
        if ($preview) {
            $attached = match ($asset->entity_type) {
                'ISSUE_ATTACHMENT' => $asset->issue_id && $asset->project_id && !$asset->page_id,
                'PAGE_DESCRIPTION' => $asset->page_id && !$asset->issue_id,
                default => false,
            };
            abort_unless($attached && !$asset->is_archived && !$asset->user_id && !$asset->comment_id && !$asset->draft_issue_id, 404);
        }
        return self::delivery($request, $asset, allowInlineImage: $inline, preview: $preview);
    }

    public static function delivery(Request $request, object $asset, bool $allowInlineImage, bool $preview = false): Response
    {
        if (!$request->query->has('content')) {
            $parameters = $request->route()->parameters() + ['content' => 1];
            if ($preview) $parameters['preview'] = 1;
            $url = URL::temporarySignedRoute($request->route()->getName(), now()->addMinutes(10),
                $parameters, absolute: false);
            if ($preview) {
                // Preserve the browser's HTTPS origin when TLS terminates at a reverse proxy.
                return new \Symfony\Component\HttpFoundation\RedirectResponse($url, 302, ['Cache-Control' => 'private, no-store']);
            }
            return redirect()->to($url)->header('Cache-Control', 'private, no-store');
        }
        abort_unless($request->hasValidRelativeSignature(), 403);
        $attributes = json_decode($asset->attributes, true, flags: JSON_THROW_ON_ERROR);
        $disk = Storage::disk('assets');
        abort_unless($disk->exists($asset->asset), 404);
        $name = is_string($attributes['name'] ?? null) ? self::fileName($attributes['name']) : 'download';
        if ($preview) return app(AttachmentPreview::class)->response($asset->asset, $name, is_string($attributes['type'] ?? null) ? $attributes['type'] : null, $request->header('Accept') === 'text/plain');
        $mime = null;
        if ($allowInlineImage) {
            // Imported attributes and object metadata can contain an uploader-supplied MIME.
            $stream = $disk->readStream($asset->asset);
            try {
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer(fread($stream, 8192));
            } finally {
                fclose($stream);
            }
        }
        $inline = in_array($mime, self::IMAGES, true);
        return $disk->response($asset->asset, $name, [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], $inline ? 'inline' : 'attachment');
    }
}
