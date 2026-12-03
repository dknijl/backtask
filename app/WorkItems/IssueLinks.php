<?php

namespace App\WorkItems;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use App\Jobs\ReadIssueLink;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Carbon\CarbonImmutable;

final class IssueLinks
{
    public function handle(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $read = $request->isMethod('GET');
            $access = ProjectAccess::resolve($request, !$read);
            $issue = $request->route('issue');
            WorkItemRead::query($access, $read ? null : false)->where('i.id', $issue)->firstOrFail(['i.id']);
            if (!$read && $access->project->role < 15) {
                ProjectAccess::denied();
            }
            $scope = ['workspace_id' => $access->project->workspace_id, 'project_id' => $access->project->id, 'issue_id' => $issue];
            $query = DB::table('issue_links')->where($scope)->whereNull('deleted_at');
            $id = $request->route('link');
            $before = $id ? (clone $query)->where('id',$id)->firstOrFail() : null;
            if ($read) {
                $render = $access->external ? new ProjectResourceProjection($access,$request,$this->resource(...)) : $this->resource(...);
                if ($before) {
                    return response()->json($render($before));
                }
                $query->orderByDesc('created_at')->orderBy('id');
                return $access->external ? ProjectCollection::page($request,$query,$render)
                    : response()->json($query->get()->map($render));
            }
            $stamp = ['updated_by_id' => $access->actor, 'updated_at' => now()];
            if ($request->isMethod('DELETE')) {
                $query->where('id', $id)->update($stamp + ['deleted_at' => now()]);
                IssueDetails::activity($access, $issue, 'link', 'deleted', $before->url, null, $id, null);
                return response()->noContent();
            }
            $input = $request->only(['url', 'title', 'metadata']);
            if (isset($input['url']) && is_string($input['url']) && !preg_match('/^[a-z][a-z0-9+.\-]*:/i', $input['url'])) {
                $input['url'] = 'http://'.$input['url'];
            }
            $validator = Validator::make($input, ['url' => [$request->isMethod('PATCH') ? 'sometimes' : 'required','url:http,https','max:8000'],
                'title' => ['nullable','string','max:255'], 'metadata' => ['array']]);
            if ($validator->fails()) {
                ProjectAccess::reject($validator->errors()->toArray(), 400);
            }
            $data = $validator->validated();
            if (isset($data['url']) && (clone $query)->where('url',$data['url'])->when($id,fn($q)=>$q->where('id','!=',$id))->exists()) {
                ProjectAccess::reject(['error' => 'URL already exists for this issue.'], 400);
            }
            if (isset($data['metadata'])) {
                $data['metadata'] = json_encode((object)$data['metadata'], JSON_THROW_ON_ERROR);
            }
            if ($before) {
                $query->where('id',$id)->update($stamp + $data);
            } else {
                $id = (string)Str::uuid();
                DB::table('issue_links')->insert($scope + $stamp + $data + ['id'=>$id,'created_at'=>now(),'created_by_id'=>$access->actor,'metadata'=>'{}']);
            }
            $row = $query->where('id',$id)->firstOrFail();
            if (!$before || $before->url !== $row->url) {
                Queue::connection('database')->pushOn('domain', new ReadIssueLink($scope, $id, hash('sha256', $row->url)));
            }
            if (!$before || $before->url !== $row->url || $before->title !== $row->title || $before->metadata !== $row->metadata) {
                IssueDetails::activity($access, $issue, 'link', $before ? 'updated' : 'created', $before?->url, $row->url, $before?->id, $id);
            }
            return response()->json($this->resource($row), $before ? 200 : 201);
        });
    }

    private function resource(object $row): array
    {
        $data = (array)$row;
        foreach (['project','workspace','issue','created_by','updated_by'] as $field) {
            $data[$field] = $data[$field.'_id'];
            unset($data[$field.'_id']);
        }
        foreach (['created_at', 'updated_at'] as $field) {
            $data[$field] = CarbonImmutable::parse($data[$field])->utc()->format('Y-m-d\TH:i:s.u\Z');
        }
        $data['metadata'] = json_decode($data['metadata'], flags: JSON_THROW_ON_ERROR);
        return $data;
    }
}
