<?php

namespace App\Space;

use App\Auth\MemberSession;
use App\Assets\EditorImageReferences;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class PublicCommentImages
{
    private static function board(string $anchor): object
    {
        $board = PublishedBoard::active()->where('b.anchor', $anchor)->lockForUpdate()->first() ?? abort(404);
        abort_unless($board->is_comments_enabled, 400, 'Comments are disabled.');
        return $board;
    }

    private static function ownComment(object $board, string $id, string $actor): void
    {
        $issue = DB::table('issue_comments')->where('id', $id)->where('workspace_id', $board->workspace_id)
            ->where('project_id', $board->entity_identifier)->where('access', 'EXTERNAL')->where('actor_id', $actor)
            ->whereNull('deleted_at')->lockForUpdate()->value('issue_id');
        abort_unless($issue && PublishedBoard::items($board)->where('i.id', $issue)->exists(), 404);
    }

    public static function grant(string $anchor, string $actor, string $type, mixed $comment): array
    {
        abort_unless($type === 'COMMENT_DESCRIPTION', 400);
        $board = self::board($anchor);
        if ($comment) {
            abort_unless(is_string($comment) && Str::isUuid($comment), 400);
            self::ownComment($board, $comment, $actor);
        }
        return ['workspace_id' => $board->workspace_id, 'project_id' => $board->entity_identifier, 'comment_id' => $comment ?: null];
    }

    public static function owned(string $anchor, object $row, string $actor): void
    {
        $board = self::board($anchor);
        abort_unless($row->workspace_id === $board->workspace_id && $row->project_id === $board->entity_identifier
            && $row->entity_type === 'COMMENT_DESCRIPTION' && $row->created_by_id === $actor && !$row->issue_id
            && !$row->page_id && !$row->draft_issue_id && !$row->user_id && !$row->is_archived, 404);
        if ($row->comment_id) {
            self::ownComment($board, $row->comment_id, $actor);
        }
    }

    public static function bind(object $board, string $comment, string $actor, array $ids): void
    {
        if (!$ids) {
            return;
        }
        $ids = array_unique($ids);
        $q = DB::table('file_assets')->whereIn('id', $ids)->where('workspace_id', $board->workspace_id)
            ->where('project_id', $board->entity_identifier)->where('entity_type', 'COMMENT_DESCRIPTION')->where('created_by_id', $actor)
            ->whereNull('issue_id')->whereNull('page_id')->whereNull('draft_issue_id')->whereNull('user_id')->whereNull('deleted_at')
            ->where('is_deleted', false)->where('is_archived', false)->where('is_uploaded', true)
            ->where(fn ($q) => $q->whereNull('comment_id')->orWhere('comment_id', $comment));
        abort_unless($q->orderBy('id')->lockForUpdate()->pluck('id')->count() === count($ids), 404, 'A comment image is unavailable.');
        $q->update(['comment_id'=>$comment, 'updated_at'=>now(), 'updated_by_id'=>$actor]);
    }

    public static function bindBody(string $html, string $anchor, string $comment, string $actor): void
    {
        if (!str_contains($html, '<img')) {
            return;
        }
        self::bind(self::board($anchor), $comment, $actor, (new EditorImageReferences($html))->ids());
    }

    public function bulk(Request $request, string $anchor, string $comment): Response
    {
        return DB::transaction(static function () use ($request, $anchor, $comment) {
            $actor = app(MemberSession::class)->lockedUser()->id ?? abort(401);
            $ids = $request->input('asset_ids');
            abort_unless(is_array($ids) && array_is_list($ids) && count($ids) > 0 && count($ids) <= 256, 400);
            foreach ($ids as $id) {
                abort_unless(is_string($id) && Str::isUuid($id), 400);
            }
            $board = self::board($anchor);
            self::ownComment($board, $comment, $actor);
            self::bind($board, $comment, $actor, $ids);
            return response()->noContent();
        });
    }

    public function restore(Request $request, string $anchor, string $asset): Response
    {
        return DB::transaction(static function () use ($anchor, $asset) {
            $actor = app(MemberSession::class)->lockedUser()->id ?? abort(401);
            $row = DB::table('file_assets')->where('id', $asset)->lockForUpdate()->first() ?? abort(404);
            self::owned($anchor, $row, $actor);
            DB::table('file_assets')->where('id', $asset)->update(['is_deleted'=>false, 'deleted_at'=>null, 'updated_by_id'=>$actor, 'updated_at'=>now()]);
            return response()->noContent();
        });
    }
}
