<?php

namespace App\Maintenance;

use App\WorkItems\IssueCreation;
use App\WorkItems\IssueSnapshots;
use App\Workspaces\SampleRows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class DemoProject
{
    private object $template;
    private array $scope;

    public function __construct(private string $workspace,private string $project,private string $owner)
    {
        $this->template=json_decode(file_get_contents(database_path('seeders/workspace.json')),flags:JSON_THROW_ON_ERROR);
        $this->scope=['workspace_id'=>$workspace,'project_id'=>$project];
    }

    public function populate(array $members,array $counts): void
    {
        $labels = $this->examples('labels','Label',50);
        $cycles = $this->examples('cycles','Cycle',$counts['cycles']);
        $modules = $this->examples('modules','Module',$counts['modules']);
        $pages = $this->examples('pages','Page',$counts['pages'],['description_html'=>'<p></p>','description_stripped'=>'']);
        foreach ($pages as $i=>$page) {
            $this->association('project_pages',['page_id'=>$page]);
            if ($i % 2 === 0) $this->association('page_labels',['page_id'=>$page,'label_id'=>$labels[$i % count($labels)]],false);
        }
        $states = DB::table('states')->where($this->scope)->orderBy('sequence')->pluck('id','group');
        $intake = DB::table('intakes')->where($this->scope)->where('is_default',true)->value('id');
        $first = null;
        for ($i=0; $i<$counts['issues']+$counts['intakes']; $i++) {
            $triage = $i >= $counts['issues'];
            $state = $triage ? 'triage' : ['backlog','started','unstarted'][$i % 3];
            $stamp = $this->scope+['created_at'=>now(),'updated_at'=>now()];
            [$id] = IssueCreation::insert($stamp,$this->owner,['name'=>($triage?'Intake ':'Work item ').($i+1),
                'state_id'=>$states[$state],'parent_id'=>!$triage && $i % 4 === 1 ? $first : null]);
            $first ??= $id;
            if ($triage) {
                $this->association('intake_issues',['intake_id'=>$intake,'issue_id'=>$id,'source'=>'IN_APP','status'=>-2,'extra'=>'{}']);
            } else {
                $this->association('issue_assignees',['assignee_id'=>$members[$i % count($members)],'issue_id'=>$id]);
                $this->association('issue_labels',['label_id'=>$labels[$i % count($labels)],'issue_id'=>$id]);
                if ($cycles) $this->association('cycle_issues',['cycle_id'=>$cycles[$i % count($cycles)],'issue_id'=>$id]);
                if ($modules) $this->association('module_issues',['module_id'=>$modules[$i % count($modules)],'issue_id'=>$id]);
            }
            $this->association('issue_activities',['issue_id'=>$id,'actor_id'=>$this->owner,'verb'=>'created','comment'=>'created the issue','epoch'=>time(),'attachments'=>'{}']);
            IssueSnapshots::recordForProject($this->workspace,$this->project,$this->owner,$id,true);
        }
    }

    private function examples(string $table,string $name,int $count,array $overrides=[]): array
    {
        $section = $this->template->{$table};
        $values = ['@workspace'=>$this->workspace,'@projects.1'=>$this->project,'@users.1'=>$this->owner];
        $ids = [];
        for ($i=0; $i<$count; $i++) {
            $ids[] = $id = (string)Str::uuid();
            $sample = (array)$section->rows[$i % count($section->rows)];
            $fields = ['id'=>$id,'name'=>$name.' '.($i+1),'sort_order'=>($i+1)*1000]+$overrides+$sample+(array)$section->defaults;
            SampleRows::insert($table,$fields,$values,now('UTC'));
        }
        return $ids;
    }

    private function association(string $table,array $fields,bool $projectScoped=true): void
    {
        $scope = $projectScoped ? $this->scope : ['workspace_id'=>$this->workspace];
        DB::table($table)->insert($scope+$fields+['id'=>(string)Str::uuid(),'created_by_id'=>$this->owner,'updated_by_id'=>$this->owner,
            'created_at'=>now(),'updated_at'=>now()]);
    }
}
