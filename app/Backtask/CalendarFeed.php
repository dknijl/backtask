<?php

namespace App\Backtask;

use App\Auth\PlaneUser;
use App\Personal\WorkspaceData;
use App\Workspaces\Workspaces;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class CalendarFeed
{
    public function manage(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $access = Operations::scope($request,false,!$request->isMethod('GET'));
            $key = ['workspace_id'=>$access->workspace->id,'user_id'=>$access->user->id];
            $rows = DB::table('backtask_calendar_subscriptions')->where($key);
            if (!$request->isMethod('GET')) {
                $rows->delete();
                if ($request->isMethod('POST')) $rows->insert($key + ['id'=>(string) Str::uuid(),'created_at'=>now()]);
            }
            $id = $rows->value('id');
            return response()->json(['url'=>$id ? URL::signedRoute('backtask.calendar.feed',['subscription'=>$id]) : null],headers:['Cache-Control'=>'private, no-store']);
        },3);
    }

    public function download(string $subscription): Response
    {
        $entry = DB::table('backtask_calendar_subscriptions')->where('id',$subscription)->first() ?? abort(404);
        abort_unless(WorkspaceMode::enabled($entry->workspace_id),404);
        $user = PlaneUser::query()->whereKey($entry->user_id)->where('is_active',true)->first() ?? abort(404);
        $workspace = Workspaces::visibleTo($user)->where('w.id',$entry->workspace_id)->first() ?? abort(404);
        $scope = new WorkspaceData($workspace,$user->id);
        $issues = $scope->issues()->whereNotNull('i.target_date')->whereExists(fn($q)=>$q->selectRaw('1')->from('issue_assignees as a')
            ->whereColumn('a.issue_id','i.id')->whereColumn('a.workspace_id','i.workspace_id')->whereColumn('a.project_id','i.project_id')
            ->whereNull('a.deleted_at')->where('a.assignee_id',$user->id))
            ->orderBy('i.target_date')->orderBy('i.id')->get(['i.id','i.name','i.target_date as date','i.updated_at']);
        $milestones = $scope->projects()->join('backtask_versions as v','v.project_id','=','p.id')
            ->where('v.archived',false)->whereNotNull('v.due_date')->orderBy('v.due_date')->orderBy('v.id')
            ->get(['v.id','v.name','v.due_date as date']);
        $lines = ['BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//Backtask//Workspace Calendar//EN','CALSCALE:GREGORIAN'];
        foreach (['issue'=>$issues,'milestone'=>$milestones] as $kind=>$events) foreach ($events as $item) {
            $date = CarbonImmutable::parse($item->date,'UTC');
            $summary = strtr($item->name,["\\"=>"\\\\",";"=>"\\;",","=>"\\,","\r\n"=>"\\n","\n"=>"\\n","\r"=>"\\n"]);
            array_push($lines,'BEGIN:VEVENT','UID:'.$kind.'-'.$item->id.'@plane.local',
                'DTSTAMP:'.CarbonImmutable::parse($item->updated_at ?? $entry->created_at,'UTC')->utc()->format('Ymd\THis\Z'),
                'DTSTART;VALUE=DATE:'.$date->format('Ymd'),'DTEND;VALUE=DATE:'.$date->addDay()->format('Ymd'),
                'SUMMARY:'.$summary,'END:VEVENT');
        }
        $lines[] = 'END:VCALENDAR';
        $result = '';
        foreach ($lines as $line) {
            while (strlen($line) > 75) {
                $part = mb_strcut($line,0,75,'UTF-8');
                $result .= $part."\r\n";
                $line = ' '.substr($line,strlen($part));
            }
            $result .= $line."\r\n";
        }
        return response($result,200,['Content-Type'=>'text/calendar; charset=utf-8','Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer']);
    }
}
