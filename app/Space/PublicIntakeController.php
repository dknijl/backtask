<?php

namespace App\Space;

use App\Auth\MemberSession;
use App\Personal\ActivityInbox;
use App\Webhooks\DomainWebhooks;
use App\WorkItems\IssueCreation;
use App\WorkItems\IssueSnapshots;
use App\WorkItems\IssueVersions;
use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemDescription;
use App\Workspaces\Projects;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class PublicIntakeController
{
    private function board(Request $request, bool $lock): object
    {
        $query = PublishedBoard::active()->where('b.anchor', $request->route('anchor'));
        $board = ($lock ? $query->lockForUpdate() : $query)->first() ?? abort(404);
        if (!$board->intake_view || !$board->intake_id) {
            ProjectAccess::reject(['error' => 'Intake is not enabled for this Project Board'], 400);
        }
        $intakes = DB::table('intakes')->where('workspace_id', $board->workspace_id)
            ->where('project_id', $board->entity_identifier)->where('id', $board->intake_id)->whereNull('deleted_at');
        if ($board->intake_id !== $request->route('intake') || !($lock ? $intakes->lockForUpdate() : $intakes)->first(['id'])) {
            ProjectAccess::reject(['error' => 'Intake does not belong to this Project Board'], 400);
        }
        return $board;
    }

    public function read(Request $request, MemberSession $session): Response
    {
        abort_unless($session->user(), 401);
        $board = $this->board($request, false);
        $rows = PublicIntakeIssues::query($board);
        if ($id = $request->route('entry')) {
            $rows->where('n.id', $id);
        } else {
            PublishedBoard::filter($rows, $request)->orderBy('n.snoozed_till')->orderBy('n.status')->orderBy('n.id');
        }
        $items = PublicIntakeIssues::resources($board, $rows->get());
        return response()->json($id ? ($items->first() ?? abort(404)) : $items);
    }

    public function write(Request $request, MemberSession $session, WorkItemDescription $description): Response
    {
        return DB::transaction(function () use ($request, $session, $description) {
            $actor = $session->lockedUser()?->id ?? abort(401);
            $board = $this->board($request, true);
            $scope = ['project_id'=>$board->entity_identifier, 'workspace_id'=>$board->workspace_id];
            $now = now();
            $stamp = $scope + ['created_at'=>$now, 'updated_at'=>$now];
            $bridge = $request->route('entry');
            $current = null;
            if ($bridge) {
                $entry = DB::table('intake_issues')->where($scope)->where('intake_id',$board->intake_id)
                    ->where('id',$bridge)->whereNull('deleted_at')->lockForUpdate()->first() ?? abort(404);
                $current = DB::table('issues')->where($scope)->where('id',$entry->issue_id)->whereNull('deleted_at')
                    ->whereNull('archived_at')->where('is_draft',false)->lockForUpdate()->first() ?? abort(404);
                if ($entry->created_by_id !== $actor) {
                    ProjectAccess::reject(['error'=>$request->isMethod('DELETE') ? 'You cannot delete intake issue' : 'You cannot edit intake issues'],400);
                }
                if ($request->isMethod('DELETE')) {
                    DB::table('intake_issues')->where('id',$bridge)->update(['deleted_at'=>$now, 'updated_at'=>$now,'updated_by_id'=>$actor]);
                    return response()->noContent();
                }
            }
            $fields = $this->fields($request, $description, $current);
            $changes = [];
            if (!$current) {
                Projects::ensureIntake($board->workspace_id,$board->entity_identifier,$board->name,$actor);
                $state = DB::table('states')->where($scope)->where('group','triage')->whereNull('deleted_at')->value('id');
                [$issue] = IssueCreation::insert($stamp,$actor,$fields + ['state_id'=>$state,'priority'=>'low']);
                $bridge = (string) Str::uuid();
                DB::table('intake_issues')->insert($stamp + ['id'=>$bridge,'issue_id'=>$issue,'intake_id'=>$board->intake_id,
                    'status'=>-2,'source'=>'IN_APP','extra'=>'{}','created_by_id'=>$actor,'updated_by_id'=>$actor]);
                $this->activity($stamp,$issue,$actor,['verb'=>'created','comment'=>'created the issue']);
            } else {
                $issue = $current->id;
                foreach (['name','description_html','description_json'] as $field) {
                    if (array_key_exists($field,$fields) && $current->$field !== $fields[$field]) {
                        $changes[$field] = [$current->$field, $fields[$field]];
                    }
                }
                if ($changes) {
                    DB::table('issues')->where($scope)->where('id',$issue)->update($fields + ['updated_at'=>$now,'updated_by_id'=>$actor]);
                    foreach ($changes as $field => [$old, $new]) {
                        $this->activity($stamp,$issue,$actor,['verb'=>'updated','field'=>$field,'comment'=>'updated the '.str_replace('_',' ',$field).' to',
                            'old_value'=>$old,'new_value'=>$new]);
                    }
                }
            }
            if (!$current || $changes) {
                IssueSnapshots::recordForProject($board->workspace_id,$board->entity_identifier,$actor,$issue);
                DomainWebhooks::recordForProject($board->workspace_id,$board->entity_identifier,$actor,'issue',$issue,$current?'updated':'created',$changes);
            }
            if (!$current || isset($changes['description_html']) || isset($changes['description_json'])) IssueVersions::record($issue,$actor);
            return response()->json(PublicIntakeIssues::resources($board, PublicIntakeIssues::query($board)->where('n.id',$bridge)->get())->first());
        }, 3);
    }

    private function fields(Request $request, WorkItemDescription $description, ?object $current): array
    {
        $raw = $request->input('issue');
        $rules = ['name'=>[$current?'sometimes':'required','required','string','max:255'],
            'description_html'=>['sometimes','string','max:1048576'],'description_json'=>['sometimes','array']];
        if (!$current) $rules['priority'] = ['sometimes','in:urgent,high,medium,low,none'];
        $validator = Validator::make(is_array($raw)?$raw:[], $rules);
        if (!is_array($raw) || $validator->fails()) ProjectAccess::reject($validator->errors()->toArray() ?: ['error'=>'Issue is required'],400);
        $data = $validator->validated();
        if (isset($data['description_json'])) {
            $json = json_encode((object) $data['description_json'],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            abort_if(strlen($json)>1048576,413);
            $data['description_json']=$json;
        }
        if ($current?->description_binary && (isset($data['description_html']) || isset($data['description_json']))) {
            abort(409,'This description requires the rich-text editor.');
        }
        if (isset($data['description_html'])) {
            if ($current && !isset($data['description_json']) && !$description->canEdit($current)) {
                abort(409, 'This description requires the rich-text editor.');
            }
            $data['description_html'] = $description->html($data['description_html']) ?: '<p></p>';
            $data['description_stripped'] = trim(html_entity_decode(strip_tags($data['description_html']), ENT_QUOTES | ENT_HTML5,'UTF-8'));
        }
        return $data;
    }

    private function activity(array $stamp, string $issue, string $actor, array $changes): void
    {
        ActivityInbox::record($stamp + $changes + ['id'=>(string) Str::uuid(), 'issue_id'=>$issue, 'actor_id'=>$actor,
            'epoch'=>now()->timestamp, 'attachments'=>'{}']);
    }
}
