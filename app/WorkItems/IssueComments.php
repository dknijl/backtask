<?php

namespace App\WorkItems;

use App\Personal\ActivityInbox;

use App\Webhooks\DomainWebhooks;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use App\Space\PublicDescription;
use App\Space\PublicCommentImages;

final readonly class IssueComments
{
    public function __construct(private CommentContent $content) {}

    public function read(Request $request): JsonResponse
    {
        $thread = CommentThread::resolve($request);
        $rows = $this->rows($thread)->orderBy('c.created_at', $thread->public ? 'asc' : 'desc')->orderBy('c.id');
        if ($comment = $request->route('comment')) {
            return response()->json($this->resource($rows->where('c.id', $comment)->firstOrFail(), $thread), headers: ['Cache-Control' => 'private, no-store']);
        }
        $render = fn ($row) => $this->resource($row, $thread);
        if (!$thread->externalApi) {
            return response()->json($rows->get()->map($render), headers: ['Cache-Control' => 'private, no-store']);
        }
        return ProjectCollection::page($request, $rows, $render);
    }

    public function history(CommentThread $thread, ?string $since): array
    {
        return $this->rows($thread)->when($since, fn ($q) => $q->where('c.created_at', '>', $since))
            ->orderBy('c.created_at')->orderBy('c.id')->get()->map(fn ($row) => $this->resource($row, $thread))->all();
    }

    public function write(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $thread = CommentThread::resolve($request, true);
            $id = $request->route('comment');
            $row = $id ? $this->rows($thread)->where('c.id', $id)->firstOrFail() : null;
            if ($row && !$thread->mayChange($row)) {
                ProjectAccess::denied();
            }
            $now = now();
            $source = DB::table('issue_comments')->where('workspace_id', $thread->workspace)
                ->where('project_id', $thread->project)->where('issue_id', $thread->issue)->whereNull('deleted_at')
                ->when($thread->public, fn ($query) => $query->where('access', 'EXTERNAL'));
            $audit = ['updated_by_id' => $thread->actor, 'updated_at' => $now];
            $stamp = ['workspace_id' => $thread->workspace, 'project_id' => $thread->project,
                'issue_id' => $thread->issue, 'created_at' => $now, 'created_by_id' => $thread->actor] + $audit;
            $changes = [];
            if ($request->isMethod('DELETE')) {
                $source->where('id', $id)->update($audit + ['deleted_at' => $now]);
                $action = 'deleted';
            } else {
                $body = $this->body($request, $row, $thread);
                if ($row) {
                    $action = 'updated';
                    foreach (['comment_html', 'access'] as $field) {
                        if (array_key_exists($field, $body) && $row->$field !== $body[$field]) {
                            $changes[$field] = [$row->$field, $body[$field]];
                        }
                    }
                    if (isset($changes['comment_html'])) {
                        $changes['comment_html'][0] = $this->content->render($row->comment_html)['comment_html'];
                        $body['edited_at'] = $now;
                        $body['description_id'] = $this->saveDescription($body, $stamp, $row->description_id);
                    }
                    if ($changes) {
                        $source->where('id', $id)->update($audit + $body);
                    }
                } else {
                    $id = (string) Str::uuid();
                    $action = 'created';
                    $body['description_id'] = $this->saveDescription($body, $stamp);
                    DB::table('issue_comments')->insert($stamp + $body + ['id' => $id, 'actor_id' => $thread->actor,
                        'comment_json' => '{}', 'attachments' => '{}']);
                }
            }
            if ($thread->anchor && isset($body['comment_html'])) {
                PublicCommentImages::bindBody($body['comment_html'], $thread->anchor, $id, $thread->actor);
            } elseif (isset($body['comment_html'])) {
                CommentImages::bind($body['comment_html'], $thread, $id);
            }
            if ($action !== 'updated' || isset($changes['comment_html'])) {
                $previous = $row ? $this->content->render($row->comment_html)['comment_html'] : null;
                $recipients = $thread->public || $thread->externalApi || $action !== 'created' ? [] : $request->validate([
                    'notify_ids'=>'sometimes|array|list|max:100','notify_ids.*'=>'uuid|distinct',
                    'mention_ids'=>'sometimes|array|list|max:100','mention_ids.*'=>'uuid|distinct',
                ]);
                $this->activity($stamp, $id, $action, $previous, $body['comment_html'] ?? null, $recipients);
            }
            DomainWebhooks::recordForProject($thread->workspace, $thread->project, $thread->actor, 'issue_comment', $id, $action, $changes);
            if ($action === 'deleted') {
                return response()->noContent();
            }
            return response()->json($this->resource($this->rows($thread)->where('c.id', $id)->firstOrFail(), $thread),
                $row ? 200 : 201);
        }, 3);
    }

    private function body(Request $request, ?object $existing, CommentThread $thread): array
    {
        $validator = Validator::make($request->all(), ['comment_html' => [$existing ? 'sometimes' : 'required', 'required', 'string', 'max:65535'],
            'access' => ['sometimes', 'in:INTERNAL,EXTERNAL']]);
        if ($validator->fails()) {
            ProjectAccess::reject($validator->errors()->toArray(), 400);
        }
        $body = $validator->validated();
        if (isset($body['comment_html'])) {
            if ($existing && !$this->canEditBody($existing, $thread)) {
                ProjectAccess::reject(['comment_html' => ['The stored comment requires its original editor.']], 409);
            }
            $body = $this->content($body['comment_html'], $thread) + $body;
            if ($body['comment_stripped'] === '' && !str_contains($body['comment_html'], '<img')) {
                ProjectAccess::reject(['comment_html' => ['A comment must contain text.']], 400);
            }
        }
        $body['access'] = $thread->public ? 'EXTERNAL' : ($body['access'] ?? $existing?->access ?? 'INTERNAL');
        return $body;
    }

    private function activity(array $stamp, string $id, string $action, ?string $old, ?string $new,array $recipients=[]): void
    {
        ActivityInbox::record($stamp + ['id' => (string) Str::uuid(), 'issue_comment_id' => $id,
            'actor_id' => $stamp['updated_by_id'], 'verb' => $action, 'field' => 'comment', 'comment' => $action.' the comment',
            'old_value' => $old, 'new_value' => $new, 'epoch' => $stamp['updated_at']->timestamp,
            'new_identifier' => $action === 'deleted' ? null : $id, 'old_identifier' => $action === 'created' ? null : $id,
            'attachments' => '{}'], $recipients['notify_ids'] ?? [], $recipients['mention_ids'] ?? []);
    }

    private function saveDescription(array $body, array $stamp, ?string $id = null): string
    {
        $values = ['description_html' => $body['comment_html'], 'description_stripped' => $body['comment_stripped'],
            'updated_by_id' => $stamp['updated_by_id'], 'updated_at' => $stamp['updated_at']];
        if ($id !== null) {
            DB::table('descriptions')->where('id', $id)->where('workspace_id', $stamp['workspace_id'])
                ->where('project_id', $stamp['project_id'])->update($values);
            return $id;
        }
        $id = (string) Str::uuid();
        DB::table('descriptions')->insert($values + ['id' => $id, 'description_json' => '{}',
            'created_at' => $stamp['created_at'], 'created_by_id' => $stamp['created_by_id'],
            'workspace_id' => $stamp['workspace_id'], 'project_id' => $stamp['project_id']]);
        return $id;
    }

    private function rows(CommentThread $thread): Builder
    {
        $rows = DB::table('issue_comments as c')->leftJoin('users as u', 'u.id', '=', 'c.actor_id')
            ->leftJoin('users as editor', 'editor.id', '=', 'c.updated_by_id')
            ->leftJoin('descriptions as d', fn ($join) => $join->on('c.description_id', '=', 'd.id')
                ->on('c.project_id', '=', 'd.project_id')->on('c.workspace_id', '=', 'd.workspace_id')->whereNull('d.deleted_at'))
            ->where('c.workspace_id', $thread->workspace)->where('c.project_id', $thread->project)
            ->where('c.issue_id', $thread->issue)->whereNull('c.deleted_at')
            ->when($thread->public, fn ($query) => $query->where('c.access', 'EXTERNAL'))->select('c.*', 'u.display_name', 'editor.display_name as editor_name', 'd.description_html as linked_html', 'd.description_json as linked_json')
            ->selectRaw('case when d.description_binary is null then 0 else 1 end as linked_binary');
        if ($thread->reactionsEnabled) {
            $aggregate = DB::connection()->getDriverName() === 'sqlite' ? 'json_group_array(json_object' : 'json_agg(json_build_object';
            $rows->selectSub(DB::table('comment_reactions as r')->leftJoin('users as reactor','reactor.id','=','r.actor_id')
                ->whereColumn('r.comment_id','c.id')->whereColumn('r.workspace_id','c.workspace_id')->whereColumn('r.project_id','c.project_id')
                ->whereNull('r.deleted_at')->selectRaw("$aggregate('actor',r.actor_id,'reaction',r.reaction,'display_name',reactor.display_name))"), 'visible_reactions');
        }
        return $rows;
    }

    private function content(string $html, CommentThread $thread, ?string $comment = null): array
    {
        $content = $this->content->render($html, $thread, $comment);
        if ($thread->anchor) {
            $content['comment_html'] = PublicDescription::render($html, $thread->anchor);
        }
        return $content;
    }

    private function canEditBody(object $row, CommentThread $thread, ?string $projection = null): bool
    {
        $empty = [null, '{}', '[]'];
        if (!in_array($row->comment_json, $empty, true) || $row->linked_binary || !in_array($row->linked_json, $empty, true)
            || ($row->description_id !== null && $row->linked_html !== $row->comment_html)) {
            return false;
        }
        // The editor sees the sanitized projection. Preserve unrepresented nodes and attributes in restored comments.
        return $row->comment_html === ($projection ?? $this->content($row->comment_html, $thread, $row->id)['comment_html']);
    }

    private function resource(object $row, CommentThread $thread): array
    {
        $mayEdit = $thread->mayChange($row);
        $content = $this->content($row->comment_html, $thread, $row->id);
        return $content + ['id' => $row->id, 'actor' => $row->actor_id,
            'actor_detail' => $row->actor_id ? ['id' => $row->actor_id, 'display_name' => $row->display_name] : null,
            'created_at' => $row->created_at, 'updated_at' => $row->updated_at, 'edited_at' => $row->edited_at,
            'access' => $row->access,
            'mayEdit' => $mayEdit && $this->canEditBody($row, $thread, $content['comment_html']), 'mayDelete' => $mayEdit] + ($thread->public ? ['comment_reactions' => json_decode($row->visible_reactions ?? '[]')] : [
                'project' => $row->project_id, 'workspace' => $row->workspace_id, 'issue' => $row->issue_id, 'parent' => $row->parent_id,
                'created_by' => $row->created_by_id, 'updated_by' => $row->updated_by_id,
                'editor_detail' => $row->edited_at && $row->updated_by_id ? ['id'=>$row->updated_by_id,'display_name'=>$row->editor_name] : null,
            ]);
    }
}
