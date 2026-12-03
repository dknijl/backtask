<?php

namespace App\Pages;

use App\Auth\MemberSession;
use App\WorkItems\ProjectAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class PagePdfController
{
    public function __invoke(Request $request, MemberSession $session, PagePdfRenderer $renderer): Response
    {
        $actor = $session->user() ?? abort(401);
        $validator = Validator::make($request->all(), [
            'pageId' => 'required|uuid', 'projectId' => 'sometimes|uuid', 'workspaceSlug' => ['required', 'string', 'max:255', 'not_regex:~[/\\\\?#%[:cntrl:]]~'],
            'fileName' => 'sometimes|string|max:255', 'title' => 'sometimes|string|max:2000',
            'author' => 'sometimes|string|max:255', 'subject' => 'sometimes|string|max:2000',
            'pageSize' => 'sometimes|in:A4,A3,A2,LETTER,LEGAL,TABLOID', 'pageOrientation' => 'sometimes|in:portrait,landscape',
            'noAssets' => 'sometimes|boolean',
        ]);
        if ($validator->fails()) {
            return response(['message' => 'Invalid request body'], 400);
        }
        $data = $validator->validated();
        $project = $data['projectId'] ?? DB::table('project_pages as link')
            ->join('workspaces as w', 'w.id', '=', 'link.workspace_id')
            ->join('project_members as pm', 'pm.project_id', '=', 'link.project_id')
            ->where('w.slug', $data['workspaceSlug'])->where('link.page_id', $data['pageId'])
            ->whereColumn('pm.workspace_id', 'w.id')->where('pm.member_id', $actor->id)
            ->where('pm.is_active', true)->whereNull('pm.deleted_at')->whereNull('link.deleted_at')
            ->orderByDesc('pm.role')->orderBy('link.project_id')->value('link.project_id') ?? abort(404);
        $access = ProjectAccess::resolve($request, slug: $data['workspaceSlug'], projectId: $project);
        $page = ProjectPages::one($access, $data['pageId']);
        $pdf = $renderer->render($page, $project, $data);
        $name = trim(preg_replace('~[/\\\\\x00-\x1f\x7f]~u', '_', $data['fileName'] ?? 'page-'.$page->id.'.pdf')) ?: 'page.pdf';
        $fallback = preg_replace('~[^a-zA-Z0-9._ -]~', '_', Str::ascii($name));
        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Length' => strlen($pdf),
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $name, $fallback ?: 'page.pdf')]);
    }
}
