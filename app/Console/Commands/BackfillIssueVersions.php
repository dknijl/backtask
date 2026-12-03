<?php

namespace App\Console\Commands;

use App\WorkItems\IssueSnapshots;
use App\WorkItems\IssueVersions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class BackfillIssueVersions extends Command
{
    protected $signature = 'plane:backfill-issue-versions {kind=all : all, snapshots, or descriptions}
        {--workspace= : Limit to the workspace with this slug} {--batch=100 : Number of candidates to read at a time}';
    protected $description = 'Create missing initial version history for imported work items. Safe to resume.';

    public function handle(): int
    {
        $kind = $this->argument('kind');
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT, ['options' => ['min_range'=>1, 'max_range'=>5000]]);
        if (config('plane.runtime') !== 'native' || !$batch || !in_array($kind, ['all','snapshots','descriptions'], true)) {
            $this->error('Use the native runtime, a documented version kind, and a batch size from 1 to 5000.');
            return self::INVALID;
        }
        $tables = match ($kind) {
            'descriptions' => ['issue_description_versions'],
            'snapshots' => ['issue_versions'],
            default => ['issue_versions','issue_description_versions'],
        };
        $issues = DB::table('issues')->whereNull('deleted_at');
        if ($slug = $this->option('workspace')) {
            $workspace = DB::table('workspaces')->where('slug', $slug)->whereNull('deleted_at')->value('id');
            if (!$workspace) {
                $this->error("Unknown workspace: {$slug}");
                return self::FAILURE;
            }
            $issues->where('workspace_id', $workspace);
        }
        $issues->where(function ($missing) use ($tables) {
            foreach ($tables as $table) {
                $missing->orWhereNotExists(fn ($sq) => $sq->from($table)->whereColumn('issue_id','issues.id')
                    ->whereColumn('workspace_id','issues.workspace_id')->whereColumn('project_id','issues.project_id')->whereNull('deleted_at'));
            }
        });
        $created = $unowned = 0;
        foreach ($issues->select('id','workspace_id','project_id')->lazyById($batch) as $candidate) {
            $count = DB::transaction(fn () => $this->initialVersions($candidate, $tables), 3);
            if ($count === null) $unowned++;
            else $created += $count;
        }
        $this->info("Created {$created} initial versions. Unowned issues skipped: {$unowned}.");
        return self::SUCCESS;
    }

    private function initialVersions(object $candidate, array $tables): ?int
    {
        $scope = ['workspace_id'=>$candidate->workspace_id,'project_id'=>$candidate->project_id];
        $project = DB::table('projects')->where('workspace_id',$candidate->workspace_id)
            ->where('id',$candidate->project_id)->lockForUpdate()->first(['id']);
        if (!$project) return 0;
        $issue = DB::table('issues')->where($scope)->where('id',$candidate->id)->whereNull('deleted_at')->lockForUpdate()->first();
        if (!$issue) return 0;
        $owner = $issue->updated_by_id ?? $issue->created_by_id ?? DB::table('project_members as pm')
            ->join('workspace_members as wm', fn ($j) => $j->on('pm.workspace_id','=','wm.workspace_id')->on('pm.member_id','=','wm.member_id'))
            ->where('pm.workspace_id',$issue->workspace_id)->where('pm.project_id',$issue->project_id)->where('pm.role',20)
            ->where('wm.role','>=',15)->where('pm.is_active',true)->where('wm.is_active',true)->whereNull('pm.deleted_at')->whereNull('wm.deleted_at')
            ->orderBy('pm.created_at')->orderBy('pm.id')->value('pm.member_id');
        if (!$owner) return null;

        $count = 0;
        foreach ($tables as $table) {
            if (DB::table($table)->where($scope)->where('issue_id',$issue->id)->whereNull('deleted_at')->exists()) continue;
            if ($table === 'issue_versions') {
                IssueSnapshots::recordForProject($issue->workspace_id, $issue->project_id, $owner, $issue->id, imported: true);
            } else {
                IssueVersions::record($issue->id, $owner);
            }
            $count++;
        }
        return $count;
    }
}
