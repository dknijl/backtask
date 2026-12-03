<?php

namespace App\Pages;

use App\Collaboration\DocumentCodec;
use App\Assets\EditorImageReferences;
use App\AttachmentSearch\IndexAttachment;
use App\WorkItems\ProjectAccess;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class PageDuplicateController
{
    public function __invoke(Request $request): JsonResponse
    {
        $written = [];
        try {
            return DB::transaction(function () use ($request, &$written) {
                $access = ProjectAccess::resolve($request, true);
                $page = ProjectPages::one($access, $request->route('page'), true);
                abort_unless($page->owned_by === $access->actor || $access->project->role >= 15, 403);
                $links = DB::table('project_pages')->where('workspace_id', $page->workspace)->where('page_id', $page->id)
                    ->whereNull('deleted_at')->orderBy('project_id')->lockForUpdate()->pluck('project_id');
                $slug = $request->route('slug');
                foreach ($links as $link) {
                    if ($link !== $access->project->id) {
                        abort_if(ProjectAccess::resolve($request, true, slug: $slug, projectId: $link)->project->role < 15, 403);
                    }
                }
                $id = (string) Str::uuid();
                $title = $page->name.' (Copy)';
                $references = new EditorImageReferences($page->description_html);
                $images = array_fill_keys($references->ids(), true);
                $downloads = $this->documentDownloads($request, $references->hrefs());
                $imageMap = $linkMap = [];
                $stamp = ['workspace_id' => $page->workspace, 'created_by_id' => $access->actor,
                    'updated_by_id' => $access->actor, 'created_at' => now(), 'updated_at' => now()];
                $json = json_decode($page->description_json, flags: JSON_THROW_ON_ERROR);
                $doc = null;
                if ($page->snapshot) {
                    try {
                        $doc = DocumentCodec::saved($page);
                    } catch (DomainException) {
                        abort(409, 'Reconcile the saved page before duplicating it.');
                    }
                }
                DB::table('pages')->insert($stamp + ['id' => $id, 'name' => $title, 'owned_by_id' => $access->actor,
                    'description_html' => $page->description_html, 'description_json' => $page->description_json,
                    'access' => $page->access, 'is_locked' => $page->is_locked, 'is_global' => false, 'color' => $page->color,
                    'parent_id' => $page->parent, 'archived_at' => $page->archived_at, 'view_props' => $page->view_props,
                    'logo_props' => $page->logo_props, 'sort_order' => DB::table('pages')->where('id', $page->id)->value('sort_order')]);
                foreach ($links as $project) {
                    DB::table('project_pages')->insert($stamp + ['id' => (string) Str::uuid(), 'page_id' => $id, 'project_id' => $project]);
                }
                foreach (array_keys($images + $downloads) as $assetId) {
                    $asset = DB::table('file_assets')->where('id', $assetId)->where('workspace_id', $page->workspace)
                        ->where('page_id', $page->id)->where('entity_type', 'PAGE_DESCRIPTION')->whereNull('comment_id')
                        ->whereNull('draft_issue_id')->whereNull('issue_id')->whereNull('user_id')->whereNull('deleted_at')
                        ->where('is_uploaded', true)->where('is_archived', false)->where('is_deleted', false)
                        ->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $access->project->id))->lockForUpdate()->first();
                    $hrefs = array_filter($downloads[$assetId] ?? [], fn ($project) => !$project || $project === $asset?->project_id);
                    if (!isset($images[$assetId]) && (!$asset || !$hrefs)) {
                        continue;
                    }
                    abort_unless($asset && Storage::disk('assets')->exists($asset->asset), 409, 'A document attachment is unavailable.');
                    $project = $asset->project_id ?? ($links->count() === 1 ? $access->project->id : null);
                    $copy = $this->copyAsset($asset, $stamp, $id, $slug, $project, $written);
                    if (isset($images[$assetId])) {
                        $imageMap[$assetId] = ['id' => $copy['id'], 'url' => $copy['url']];
                    }
                    foreach (array_keys($hrefs) as $href) {
                        $linkMap[$href] = $copy['download'];
                    }
                }
                if ($doc) {
                    try {
                        $doc = DocumentCodec::duplicate($doc->snapshot, $imageMap, $title, $linkMap);
                    } catch (DomainException) {
                        abort(409, 'The document cannot be duplicated without losing content.');
                    }
                    $html = $doc->projection->html;
                    $json = $doc->projection->json;
                    $binary = DB::connection()->getDriverName() === 'sqlite' ? "CAST(decode(?, 'base64') AS BLOB)" : "decode(?, 'base64')";
                    DB::update("UPDATE pages SET description_binary=$binary WHERE id=?", [$doc->snapshot, $id]);
                } else {
                    $html = $references->html($imageMap, $linkMap);
                    if (is_object($json)) {
                        EditorImageReferences::json($json, $imageMap, $linkMap);
                    }
                }
                DB::table('pages')->where('id', $id)->update(['description_html' => $html,
                    'description_json' => json_encode($json, JSON_THROW_ON_ERROR), 'description_stripped' => strip_tags($html)]);
                return response()->json(ProjectPages::resource($access, ProjectPages::one($access, $id)), 201);
            });
        } catch (Throwable $error) {
            if ($written) {
                Storage::disk('assets')->delete($written);
            }
            throw $error;
        }
    }

    private function documentDownloads(Request $request, array $hrefs): array
    {
        $origin = $request->getSchemeAndHttpHost();
        $slug = $request->route('slug');
        $project = $request->route('project');
        $downloads = [];
        foreach ($hrefs as $href) {
            $path = rtrim(str_starts_with($href, $origin.'/') ? substr($href, strlen($origin)) : $href, '/');
            $asset = basename($path);
            if (!Str::isUuid($asset)) {
                continue;
            }
            if ($path === route('assets.project.download', compact('slug', 'project', 'asset'), false)) {
                $downloads[$asset][$href] = $project;
            } elseif ($path === route('assets.workspace.download', compact('slug', 'asset'), false)) {
                $downloads[$asset][$href] = null;
            }
        }
        return $downloads;
    }

    private function copyAsset(object $asset, array $stamp, string $page, string $slug, ?string $project, array &$written): array
    {
        $id = (string) Str::uuid();
        $key = $stamp['workspace_id'].'/'.$id.'/'.basename($asset->asset);
        $written[] = $key;
        abort_unless(Storage::disk('assets')->copy($asset->asset, $key), 409, 'A document attachment could not be copied.');
        DB::table('file_assets')->insert($stamp + ['id' => $id, 'asset' => $key, 'entity_type' => 'PAGE_DESCRIPTION',
            'page_id' => $page, 'project_id' => $project, 'attributes' => $asset->attributes, 'size' => $asset->size,
            'storage_metadata' => $asset->storage_metadata, 'is_deleted' => false, 'is_uploaded' => true, 'is_archived' => false]);
        IndexAttachment::enqueue('document', $id);
        $route = $project ? 'assets.project.' : 'assets.workspace.';
        $params = ['slug' => $slug, 'asset' => $id] + ($project ? ['project' => $project] : []);
        return ['id' => $id, 'url' => route($route.'read', $params, false).'/',
            'download' => route($route.'download', $params, false).'/'];
    }
}
