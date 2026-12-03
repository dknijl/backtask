<?php

namespace App\Console\Commands;

use App\WorkItems\IssueCreation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RepairIssueSequences extends Command
{
    protected $signature = 'plane:repair-issue-sequences {workspace : Workspace slug} {identifier : PROJECT-123}
        {--dry-run : Show the issues and proposed numbers without writing}';
    protected $description = 'Keep the oldest matching issue number and allocate free numbers to imported duplicates';

    public function handle(): int
    {
        if (config('plane.runtime') !== 'native' || !preg_match('/^(.+)-([1-9][0-9]{0,9})$/D', $this->argument('identifier'), $parts)) {
            $this->error('Use the native runtime and a project issue identifier such as TEAM-3.');
            return self::INVALID;
        }
        return DB::transaction(function () use ($parts) {
            $project = DB::table('projects as p')->join('workspaces as w','p.workspace_id','=','w.id')
                ->where('w.slug',$this->argument('workspace'))->where('p.identifier', mb_strtoupper($parts[1]))
                ->whereNull('p.deleted_at')->whereNull('w.deleted_at')->lockForUpdate()->first(['p.id','p.workspace_id']);
            if (!$project) {
                $this->error('Workspace or project not found.');
                return self::FAILURE;
            }
            $scope = ['workspace_id'=>$project->workspace_id, 'project_id'=>$project->id];
            $next = IssueCreation::nextSequence($project->id);
            $issues = DB::table('issues')->where($scope)->where('sequence_id',(int)$parts[2])->whereNull('deleted_at')
                ->orderBy('created_at')->orderBy('id')->lockForUpdate()->get(['id']);
            if ($issues->isEmpty()) {
                $this->error('Work item not found.');
                return self::FAILURE;
            }
            foreach ($issues->skip(1) as $issue) {
                $number = $next++;
                $this->line($issue->id.' → '.$parts[1].'-'.$number);
                if ($this->option('dry-run')) continue;
                DB::table('issues')->where($scope)->where('id',$issue->id)->update(['sequence_id'=>$number]);
                $reservations=DB::table('issue_sequences')->where($scope)->where('issue_id',$issue->id)
                    ->where('sequence',(int)$parts[2])->where('deleted',false)->whereNull('deleted_at');
                if (!$reservations->update(['sequence'=>$number,'updated_at'=>now()])) {
                    DB::table('issue_sequences')->insert($scope+['id'=>(string)Str::uuid(),'issue_id'=>$issue->id,
                        'sequence'=>$number,'deleted'=>false,'created_at'=>now(),'updated_at'=>now()]);
                }
            }
            $this->info(($this->option('dry-run') ? 'Proposed repairs: ' : 'Repaired duplicates: ').($issues->count()-1));
            return self::SUCCESS;
        },3);
    }
}
