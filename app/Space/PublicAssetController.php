<?php

namespace App\Space;

use App\Assets\AssetController;
use App\Auth\MemberSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class PublicAssetController
{
    public function __invoke(Request $request, string $anchor, string $asset): Response
    {
        $board = PublishedBoard::byAnchor($anchor);
        $row = DB::table('file_assets')->where('id', $asset)->where('workspace_id', $board->workspace_id)
            ->where('project_id', $board->entity_identifier)->whereNull('deleted_at')->where('is_uploaded', true)
            ->where('is_deleted', false)->where('is_archived', false)->whereNull('draft_issue_id')->whereNull('page_id')
            ->whereNull('user_id')->first() ?? abort(404);
        if ($row->entity_type === 'ISSUE_DESCRIPTION' && !$row->comment_id) {
            $issue = $row->issue_id;
        } elseif ($row->entity_type === 'COMMENT_DESCRIPTION' && !$row->issue_id && $board->is_comments_enabled) {
            if (!$row->comment_id && $row->created_by_id && app(MemberSession::class)->user()?->id === $row->created_by_id) {
                return AssetController::delivery($request, $row, allowInlineImage: true);
            }
            $issue = DB::table('issue_comments')->where('id', $row->comment_id)->where('workspace_id', $board->workspace_id)
                ->where('project_id', $board->entity_identifier)->where('access', 'EXTERNAL')->whereNull('deleted_at')->value('issue_id');
        } else {
            abort(404);
        }
        abort_unless($issue && PublishedBoard::items($board)->where('i.id', $issue)->exists(), 404);
        return AssetController::delivery($request, $row, allowInlineImage: true);
    }
}
