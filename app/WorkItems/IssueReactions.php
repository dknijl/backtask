<?php

namespace App\WorkItems;

use App\Personal\ActivityInbox;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class IssueReactions
{
    public function __invoke(Request $request): Response
    {
        return DB::transaction(function () use ($request): Response {
            $writing = !$request->isMethodSafe();
            $access = ProjectAccess::resolve($request, $writing);
            $scope = ['workspace_id' => $access->project->workspace_id, 'project_id' => $access->project->id];
            $parent = $request->route('comment') ? 'comment' : 'issue';
            $id = $request->route($parent);
            $issueId = $parent === 'issue' ? $id : DB::table('issue_comments')->where($scope)->where('id', $id)
                ->whereNull('deleted_at')->value('issue_id');
            abort_unless($issueId, 404);
            WorkItemRead::conversationIssue($access, $issueId);
            $table = $parent.'_reactions';
            $rows = DB::table($table)->where($scope)->where($parent.'_id', $id)->whereNull('deleted_at');
            if (!$writing) {
                $records = $rows->orderByDesc('created_at')->get();
                $people = DB::table('users')->whereIn('id', $records->pluck('actor_id')->unique())
                    ->get(['id','display_name','first_name','last_name'])->keyBy('id');
                return response()->json($records->map(fn ($row) => $this->resource($row, $parent, $people->get($row->actor_id), $access->actor)));
            }
            $remove = $request->isMethod('DELETE');
            $code = $remove ? $request->route('code') : $request->input('reaction');
            $validator = Validator::make(['reaction'=>$code], ['reaction'=>['required','string','max:255','not_regex:~/~']]);
            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }
            $mine = $rows->where('actor_id', $access->actor)->where('reaction', $code);
            $row = (clone $mine)->lockForUpdate()->first();
            $audit = ['updated_at'=>now(), 'updated_by_id'=>$access->actor];
            if ($remove) {
                abort_unless($row, 404);
                $mine->update($audit + ['deleted_at'=>now()]);
            } elseif (!$row) {
                DB::table($table)->insert($scope + $audit + ['id'=>(string) Str::uuid(), $parent.'_id'=>$id,
                    'actor_id'=>$access->actor, 'reaction'=>$code, 'created_at'=>now(), 'created_by_id'=>$access->actor]);
            } else {
                return response()->json($this->resource($row, $parent, $this->person($access->actor), $access->actor), 201);
            }
            $row ??= $mine->firstOrFail();
            ActivityInbox::record($scope + $audit + ['id'=>(string) Str::uuid(), 'issue_id'=>$issueId,
                'issue_comment_id'=>$parent === 'comment' ? $id : null, 'actor_id'=>$access->actor, 'created_at'=>now(),
                'epoch'=>now()->timestamp, 'attachments'=>'{}', 'field'=>'reaction', 'verb'=>$remove ? 'deleted' : 'created',
                'comment'=>$remove ? 'removed the reaction' : 'added the reaction', 'old_identifier'=>$remove ? $row->id : null,
                'new_identifier'=>$remove ? null : $row->id, 'old_value'=>$remove ? $code : null, 'new_value'=>$remove ? null : $code]);
            return $remove ? response()->noContent() : response()->json($this->resource($row, $parent, $this->person($access->actor), $access->actor), 201);
        }, 3);
    }

    private function person(string $actor): object
    {
        return DB::table('users')->where('id', $actor)->firstOrFail(['id','display_name','first_name','last_name']);
    }

    private function resource(object $row, string $parent, ?object $actor, string $viewer): array
    {
        return ['id'=>$row->id, $parent=>$row->{$parent.'_id'}, 'reaction'=>$row->reaction,
            'actor'=>$row->actor_id, 'display_name'=>$actor?->display_name, 'actor_detail'=>$actor,
            'mine'=>$row->actor_id === $viewer, 'workspace'=>$row->workspace_id, 'project'=>$row->project_id,
            'deleted_at'=>null, 'created_at'=>$row->created_at, 'updated_at'=>$row->updated_at,
            'created_by'=>$row->created_by_id, 'updated_by'=>$row->updated_by_id];
    }
}
