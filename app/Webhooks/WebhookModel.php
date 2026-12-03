<?php

namespace App\Webhooks;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class WebhookModel
{
    /** Field order and nested resources follow the webhook serializers on the retained checkpoint. */
    private const FIELDS = [
        'issue' => ['id','labels','assignees','state','description','created_at','updated_at','deleted_at','point','name','description_json',
            'description_html','description_stripped','description_binary','priority','start_date','target_date','sequence_id','sort_order',
            'completed_at','archived_at','is_draft','external_source','external_id','created_by','updated_by','project','workspace','parent','estimate_point','type'],
        'cycle' => ['id','created_at','updated_at','deleted_at','name','description','start_date','end_date','view_props','sort_order','external_source',
            'external_id','progress_snapshot','archived_at','logo_props','timezone','version','created_by','updated_by','project','workspace','owned_by'],
        'module' => ['id','created_at','updated_at','deleted_at','name','description','description_text','description_html','start_date','target_date',
            'status','view_props','sort_order','external_source','external_id','archived_at','logo_props','created_by','updated_by','project','workspace','lead','members'],
        'issue_comment' => ['id','created_at','updated_at','deleted_at','comment_html','attachments','access','external_source','external_id','edited_at',
            'created_by','updated_by','project','workspace','description','issue','actor','parent'],
        'cycle_issue' => ['id','created_at','updated_at','deleted_at','created_by','updated_by','project','workspace','issue','cycle'],
        'module_issue' => ['id','created_at','updated_at','deleted_at','created_by','updated_by','project','workspace','module','issue'],
    ];

    public static function actor(string $id): array
    {
        return self::user(DB::table('users')->where('id', $id)->firstOrFail(['id','first_name','last_name','email','avatar','avatar_asset_id','display_name']));
    }

    private static function user(object $user): array
    {
        return ['id' => $user->id, 'first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => $user->email,
            'avatar' => $user->avatar, 'avatar_url' => $user->avatar_asset_id ? '/api/assets/v2/static/'.$user->avatar_asset_id.'/' : ($user->avatar ?: null),
            'display_name' => $user->display_name];
    }

    public static function snapshot(string $workspace, string $project, string $event, string $id): array
    {
        if ($event === 'project') {
            return \App\Workspaces\Projects::serialized(DB::table('projects')->where('workspace_id', $workspace)->where('id', $project)->where('id', $id)->firstOrFail());
        }
        $table = match ($event) {
            'issue' => 'issues', 'cycle' => 'cycles', 'module' => 'modules', 'issue_comment' => 'issue_comments',
            'cycle_issue' => 'cycle_issues', 'module_issue' => 'module_issues',
        };
        $query = DB::table($table.' as m')->where('m.workspace_id', $workspace)
            ->where('m.project_id', $project)->where('m.id', $id)->whereNull('m.deleted_at');
        if (DB::connection()->getDriverName() === 'sqlite') {
            $source = (array) $query->firstOrFail();
            foreach (['description_json', 'view_props', 'logo_props', 'progress_snapshot', 'description_text',
                ...($event === 'module' ? ['description_html'] : [])] as $key) {
                if (isset($source[$key])) {
                    $source[$key] = json_decode($source[$key], flags: JSON_THROW_ON_ERROR);
                }
            }
            if ($event === 'issue_comment') {
                $source['attachments'] = json_decode($source['attachments'], true) ?? [];
            }
            if ($event === 'issue') {
                $source['is_draft'] = (bool) $source['is_draft'];
            }
        } else {
            $source = get_object_vars(json_decode($query->selectRaw('to_jsonb(m) as body')->firstOrFail()->body, flags: JSON_THROW_ON_ERROR));
        }
        if ($event === 'issue') {
            $source['description'] = $source['description_json'];
            if ($source['description_binary'] !== null) {
                $source['description_binary'] = DB::table('issues')->where('id', $id)
                    ->selectRaw("encode(description_binary,'base64') as encoded")->value('encoded');
                $source['description_binary'] = str_replace("\n", '', $source['description_binary']);
            }
            $source['state'] = DB::table('states')->where('id', $source['state_id'])->where('project_id', $source['project_id'])
                ->first(['id', 'name', 'color', 'group']);
            $source['labels'] = self::links($source, 'issue_labels')->join('labels as l', 'l.id', '=', 'link.label_id')
                ->whereColumn('l.workspace_id', 'link.workspace_id')->get(['l.id', 'l.name', 'l.color'])->all();
            $source['assignees'] = self::links($source, 'issue_assignees')->join('users as u', 'u.id', '=', 'link.assignee_id')
                ->get(['u.id','u.first_name','u.last_name','u.email','u.avatar','u.avatar_asset_id','u.display_name'])
                ->map(self::user(...))->all();
        } elseif ($event === 'module') {
            $source['members'] = DB::table('module_members')->where('workspace_id', $source['workspace_id'])
                ->where('project_id', $source['project_id'])->where('module_id', $id)->whereNull('module_members.deleted_at')
                ->join('users', 'users.id', '=', 'module_members.member_id')->orderByDesc('users.created_at')->pluck('member_id')->all();
        }
        $data = [];
        foreach (self::FIELDS[$event] as $key) {
            $value = array_key_exists($key, $source) ? $source[$key] : $source[$key.'_id'];
            if ($value !== null && is_string($value) && (str_ends_with($key, '_at') || $event === 'cycle' && in_array($key, ['start_date', 'end_date'], true))
                && strlen($value) > 10) {
                $date = (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
                $value = $date->format($date->format('u') === '000000' ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:s.u\Z');
            }
            $data[$key] = $key === 'sort_order' ? (float) $value : $value;
        }
        return $data;
    }

    private static function links(array $issue, string $table): Builder
    {
        return DB::table($table.' as link')->where('link.issue_id', $issue['id'])->where('link.project_id', $issue['project_id'])
            ->where('link.workspace_id', $issue['workspace_id'])->whereNull('link.deleted_at')->orderByDesc('link.created_at')->orderBy('link.id');
    }
}
