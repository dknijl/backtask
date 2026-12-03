<?php

namespace App\Console\Commands;

use App\Auth\PlaneUser;
use App\Maintenance\DemoProject;
use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use JsonException;

final class DemoWorkspace extends Command
{
    protected $signature = 'plane:demo-workspace {slug : New workspace slug} {owner : Existing member email}
        {--name=Demo : Workspace name} {--member=* : Additional existing account emails, one per option}
        {--project=* : One JSON object per project containing counts for issues, cycles, modules, pages and intakes}';
    protected $description = 'Generate a new example workspace with the selected project sizes';

    public function handle(): int
    {
        $slug = mb_strtolower(trim($this->argument('slug')));
        $name = trim($this->option('name'));
        if (config('plane.runtime') !== 'native' || !preg_match('/^[a-z0-9_-]{1,48}$/D',$slug) || in_array($slug,Workspaces::RESERVED,true)
            || !preg_match('/[\p{L}\p{N}]/u',$name) || mb_strlen($name) > 80) {
            $this->error('Supply a new workspace slug and a name of up to 80 characters.');
            return self::FAILURE;
        }
        try {
            $projects = array_map($this->sizes(...),$this->option('project') ?: ['{"issues":7,"cycles":2,"modules":3,"pages":2,"intakes":1}']);
            DB::transaction(function () use ($slug,$name,$projects) {
                $emails = array_values(array_unique(array_map(static fn ($e)=>mb_strtolower(trim($e)),[$this->argument('owner'),...$this->option('member')])));
                $people = PlaneUser::whereIn('email',$emails)->where('is_bot',false)->where('is_active',true)->lockForUpdate()->get()->keyBy('email');
                if ($people->count() !== count($emails)) throw new DomainException('Each email must identify an existing active account.');
                if (DB::table('workspaces')->whereRaw('lower(slug)=?',[$slug])->exists()) throw new DomainException('The workspace slug is in use.');
                $owner = $people[$emails[0]];
                $workspace = Workspaces::create($owner,['name'=>$name,'slug'=>$slug]);
                $members = $people->pluck('id')->all();
                foreach (array_diff($members,[$owner->id]) as $member) Workspaces::addMember($workspace->id,$member,20,$owner->id);
                foreach ($projects as $index=>$counts) {
                    $identifier = 'DEMO'.($index+1);
                    $project = Projects::create($workspace,$owner->id,['name'=>$name.' '.($index+1),'identifier'=>$identifier,'intake_view'=>true,'cycle_view'=>true,'module_view'=>true]);
                    foreach (array_diff($members,[$owner->id]) as $member) Projects::addMember($workspace->id,$project,$member,20,$owner->id);
                    (new DemoProject($workspace->id,$project,$owner->id))->populate($members,$counts);
                }
            },3);
        } catch (DomainException|JsonException|UniqueConstraintViolationException $error) {
            $this->error($error instanceof UniqueConstraintViolationException ? 'A conflicting record already exists.' : $error->getMessage());
            return self::FAILURE;
        }
        $this->info('Created example workspace '.$slug.' with '.count($projects).' project(s).');
        return self::SUCCESS;
    }

    private function sizes(string $value): array
    {
        $fields = ['issues'=>0,'cycles'=>0,'modules'=>0,'pages'=>0,'intakes'=>0];
        $object = json_decode($value,flags:JSON_THROW_ON_ERROR);
        if (!$object instanceof \stdClass || array_diff_key((array)$object,$fields)) throw new DomainException('Invalid project counts.');
        $counts = (array)$object + $fields;
        foreach ($counts as $count) if (!is_int($count) || $count < 0) throw new DomainException('Project counts must be nonnegative integers.');
        return $counts;
    }
}
