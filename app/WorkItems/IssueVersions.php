<?php

namespace App\WorkItems;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IssueVersions
{
    public function read(Request $request): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $issue = WorkItemRead::conversationIssue($access, $request->route('issue'), includeArchived: true);
        if ($request->routeIs('member.intake.versions')) {
            abort_unless(DB::table('intake_issues')->where('workspace_id', $access->project->workspace_id)
                ->where('project_id', $access->project->id)->where('issue_id', $issue->id)->whereNull('deleted_at')->exists(), 404);
        }
        $query = DB::table('issue_description_versions')->where('workspace_id', $access->project->workspace_id)
            ->where('project_id', $access->project->id)->where('issue_id', $issue->id)->whereNull('deleted_at')
            ->select('id', 'project_id as project', 'workspace_id as workspace', 'issue_id as issue', 'owned_by_id as owned_by',
                'created_by_id as created_by', 'updated_by_id as updated_by', 'created_at', 'updated_at', 'last_saved_at');
        if ($version = $request->route('version')) {
            $row = $query->where('id', $version)->addSelect('description_binary', 'description_html', 'description_json', 'description_stripped')->firstOrFail();
            $binary = $row->description_binary;
            $row->description_binary = $binary === null ? null : base64_encode(is_resource($binary) ? stream_get_contents($binary) : $binary);
            $row->description_json = json_decode($row->description_json);
            $row->description_display_html = app(WorkItemDescription::class)->html($row->description_html);
            return response()->json($row);
        }
        return ProjectCollection::page($request, $query->orderByDesc('last_saved_at')->orderByDesc('created_at')->orderByDesc('id'), fn ($row) => $row);
    }

    /** Caller holds the issue mutation transaction and records the final saved description. */
    public static function record(string $id, string $actor): void
    {
        $issue = DB::table('issues')->where('id', $id)->firstOrFail();
        $query = DB::table('issue_description_versions')->where('issue_id', $id)->whereNull('deleted_at');
        $last = (clone $query)->orderByDesc('last_saved_at')->orderByDesc('id')->first();
        $now = CarbonImmutable::now('UTC');
        $stamp = $now->format('Y-m-d H:i:s.u');
        $fields = ['description_json' => $issue->description_json, 'description_binary' => $issue->description_binary,
            'description_html' => $issue->description_html, 'description_stripped' => $issue->description_stripped,
            'last_saved_at' => $stamp, 'updated_at' => $stamp, 'updated_by_id' => $issue->updated_by_id];
        if ($last && $actor === $last->owned_by_id && CarbonImmutable::parse($last->last_saved_at)->gte($now->subMinutes(10))) {
            $query->where('id', $last->id)->update($fields);
        } else {
            DB::table('issue_description_versions')->insert($fields + ['id' => (string) Str::uuid(), 'created_at' => $stamp,
                'created_by_id' => $issue->created_by_id, 'owned_by_id' => $actor, 'issue_id' => $id,
                'workspace_id' => $issue->workspace_id, 'project_id' => $issue->project_id]);
        }
    }
}
