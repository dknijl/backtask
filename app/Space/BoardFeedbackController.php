<?php

namespace App\Space;

use App\Auth\MemberSession;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class BoardFeedbackController
{
    public function read(Request $request, MemberSession $session): Response
    {
        abort_unless($session->user(), 401);
        $board = PublishedBoard::byAnchor($request->route('anchor'));
        [$table, $column, $field] = $this->kind($request);
        if (!$this->enabled($board, $field, $column)) {
            return response()->json([]);
        }
        $this->issue($board, $request, $column);
        $rows = $this->rows($board, $table, $column, $request->route($column))->orderByDesc('created_at')->orderBy('id');
        return response()->json($rows->get([$column.'_id as '.$column, $field, 'actor_id as actor', 'project_id as project', 'workspace_id as workspace']));
    }

    public function write(Request $request, MemberSession $session): Response
    {
        return DB::transaction(function () use ($request, $session): Response {
            $user = $session->lockedUser() ?? abort(401);
            $board = PublishedBoard::active()->where('b.anchor', $request->route('anchor'))->lockForUpdate()->first() ?? abort(404);
            [$table, $column, $field] = $this->kind($request);
            abort_unless($this->enabled($board, $field, $column), 400);
            $issue = $this->issue($board, $request, $column);
            $parent = $request->route($column);
            $deleting = $request->isMethod('delete');
            $value = $field === 'vote' ? $request->input('vote', 1) : ($deleting ? $request->route('code') : $request->input('reaction'));
            $rule = $field === 'vote' ? ['required', 'integer', 'in:-1,1'] : ['required', 'string', 'max:255', 'not_regex:~/~'];
            $validation = Validator::make([$field => $value], [$field => $rule]);
            if ($validation->fails()) {
                return response()->json($validation->errors(), 400);
            }
            if ($field === 'vote') {
                $value = (int) $value;
            }
            $query = $this->rows($board, $table, $column, $parent)->where('actor_id', $user->id);
            if ($field === 'reaction') {
                $query->where('reaction', $value);
            }
            $current = $query->lockForUpdate()->first();
            $id = $current->id ?? (string) Str::uuid();
            $scope = ['workspace_id' => $board->workspace_id, 'project_id' => $board->entity_identifier];
            $audit = ['updated_at' => now(), 'updated_by_id' => $user->id];
            $stamp = $scope + $audit + ['created_at' => now(), 'created_by_id' => $user->id];
            if ($deleting) {
                abort_unless($current, 404);
                $value = $current->$field;
                $query->update($audit + ['deleted_at' => now()]);
            } elseif (!$current) {
                DB::table($table)->insert($stamp + ['id' => $id, $column.'_id' => $parent, $field => $value, 'actor_id' => $user->id]);
            } elseif ($current->$field !== $value) {
                $query->update($audit + [$field => $value]);
            }
            if (!$deleting) {
                $member = DB::table('project_members')->where($scope)->where('member_id', $user->id)->where('is_active', true)->whereNull('deleted_at')->exists();
                if (!$member && !DB::table('project_public_members')->where($scope)->where('member_id', $user->id)->whereNull('deleted_at')->exists()) {
                    DB::table('project_public_members')->insert($stamp + ['id' => (string) Str::uuid(), 'member_id' => $user->id]);
                }
            }
            if ($deleting || !$current || $current->$field !== $value) {
                DB::table('issue_activities')->insert($stamp + ['id' => (string) Str::uuid(), 'issue_id' => $issue, 'actor_id' => $user->id,
                    'epoch' => now()->timestamp, 'attachments' => '{}', 'field' => $field, 'verb' => $deleting ? 'deleted' : 'created',
                    'comment' => ($deleting ? 'removed the ' : 'added the ').$field, 'old_identifier' => $current->id ?? null,
                    'new_identifier' => $deleting ? null : $id, 'old_value' => $current->$field ?? null, 'new_value' => $deleting ? null : $value]);
            }
            return $deleting ? response()->noContent() : response()->json([
                $column => $parent, $field => $value, 'actor' => $user->id, 'workspace' => $board->workspace_id, 'project' => $board->entity_identifier,
            ], 201);
        });
    }

    private function kind(Request $request): array
    {
        if ($request->route('comment') !== null) {
            return ['comment_reactions', 'comment', 'reaction'];
        }
        return $request->routeIs('space.votes.*') ? ['issue_votes', 'issue', 'vote'] : ['issue_reactions', 'issue', 'reaction'];
    }

    private function enabled(object $board, string $field, string $column): bool
    {
        return ($field === 'vote' ? $board->is_votes_enabled : $board->is_reactions_enabled)
            && ($column !== 'comment' || $board->is_comments_enabled);
    }

    private function issue(object $board, Request $request, string $column): string
    {
        $id = $request->route('issue');
        if ($column === 'comment') {
            $id = DB::table('issue_comments')->where('workspace_id', $board->workspace_id)->where('project_id', $board->entity_identifier)
                ->where('id', $request->route('comment'))->where('access', 'EXTERNAL')->whereNull('deleted_at')->value('issue_id');
        }
        abort_unless($id && PublishedBoard::items($board)->where('i.id', $id)->exists(), 404);
        return $id;
    }

    private function rows(object $board, string $table, string $column, string $id): Builder
    {
        return DB::table($table)->where('workspace_id', $board->workspace_id)->where('project_id', $board->entity_identifier)
            ->where($column.'_id', $id)->whereNull('deleted_at');
    }
}
