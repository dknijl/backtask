<?php

namespace App\Personal;

use App\Mail\PlaneSmtp;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Address;

final readonly class MailAnalyticReport implements ShouldQueue
{
    // An ambiguous SMTP handoff must not automatically send a duplicate report.
    public int $tries;
    public function __construct(private string $workspace, private string $actor, private array $input, private string $receipt)
    {
        $this->tries=1;
    }

    public function handle(): void
    {
        $member=DB::table('workspace_members as wm')->join('workspaces as w','w.id','=','wm.workspace_id')->join('users as u','u.id','=','wm.member_id')
            ->where('wm.workspace_id',$this->workspace)->where('wm.member_id',$this->actor)->where('wm.is_active',true)->whereIn('wm.role',[15,20])
            ->whereNull('wm.deleted_at')->whereNull('w.deleted_at')->where('u.is_active',true)->first(['w.id','w.slug','wm.role','u.email']);
        if (!$member)return;
        $report=AnalyticPlot::build(new WorkspaceData($member,$this->actor),$this->input);
        $csv=self::csv($report,$this->input);
        $config=PlaneSmtp::configuration();
        $sender=Address::create($config['sender']);
        $mailer=Mail::build($config);
        PlaneSmtp::connect($mailer,$this->receipt);
        $mailer->raw('Your analytics report is attached.',function(Message $message)use($sender,$member,$csv){
            $message->from($sender->getAddress(),$sender->getName())->to($member->email)->subject('Your Export is ready')
                ->attachData($csv,$member->slug.'-analytics.csv',['mime'=>'text/csv']);
            $message->getSymfonyMessage()->getHeaders()->addIdHeader('Message-ID',$this->receipt.'@plane.local');
        });
    }

    public static function csv(array $report,array $input): string
    {
        [$axis,$measure,$segment]=AnalyticPlot::axes($input);
        $labels=['state_id'=>'State','state__group'=>'State Group','labels__id'=>'Label','assignees__id'=>'Assignee Name','start_date'=>'Start Date','target_date'=>'Due Date',
            'completed_at'=>'Completed At','created_at'=>'Created At','issue_count'=>'Issue Count','priority'=>'Priority','estimate'=>'Estimate','estimate_point__value'=>'Estimate point','issue_cycle__cycle_id'=>'Cycle','issue_module__module_id'=>'Module'];
        $names=[];
        foreach($report['extras'] as $details)foreach($details as $row){
            $id=reset($row);
            $names[$id]=$row['state__name']??$row['labels__name']??$row['issue_cycle__cycle__name']??$row['issue_module__module__name']??trim(($row['assignees__first_name']??'').' '.($row['assignees__last_name']??''));
        }
        $segments=[];
        $key=$measure==='issue_count'?'count':'estimate';
        foreach($report['distribution'] as $group)foreach($group as $r)if ($segment)$segments[(string)$r['segment']]=true;
        $out=fopen('php://temp','w+');
        $write=static function(array $cells)use($out){
            $safe=array_map(fn($v)=>is_string($v)&&preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u',$v)?"'".$v:$v,$cells);
            fputcsv($out,$safe,',','"','',"\r\n");
        };
        $write([$labels[$axis],$labels[$measure],...array_map(fn($s)=>$names[$s]??$s,array_keys($segments))]);
        foreach($report['distribution'] as $name=>$group){
            $row=[$names[$name]??$name,array_sum(array_column($group,$key))];
            $values=array_column($group,$key,'segment');
            foreach(array_keys($segments)as $s)$row[]=$values[$s]??0;
            $write($row);
        }
        rewind($out);
        $text=stream_get_contents($out);
        fclose($out);
        return $text;
    }
}
