<?php

namespace App\Backtask;

use App\Workspaces\Projects;
use App\Workspaces\WorkspaceAccess;
use App\Workspaces\Workspaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class Teams
{
    private function access(Request $request,bool $write = false): WorkspaceAccess
    {
        $access = WorkspaceAccess::resolve($request,$write);
        abort_unless(WorkspaceMode::enabled($access->workspace->id),404);
        abort_if($access->workspace->role < ($write ? 20 : 15),403);
        return $access;
    }

    private function projects(WorkspaceAccess $access): Collection
    {
        return Projects::visibleTo($access->workspace,$access->user)->whereNotNull('pm.id')->whereNull('p.archived_at')
            ->orderBy('p.name')->get(['p.id','p.name'])->map(fn($p)=>['id'=>$p->id,'name'=>$p->name])->keyBy('id');
    }

    private function members(WorkspaceAccess $access): Collection
    {
        return Workspaces::members($access->workspace->id)->join('users as u','u.id','=','workspace_members.member_id')
            ->where('u.is_active',true)->where('u.is_bot',false)->orderBy('u.display_name')->get(['u.id','u.display_name as name','workspace_members.role'])
            ->keyBy('id');
    }

    public function index(Request $request): JsonResponse
    {
        $access = $this->access($request);
        $projects = $this->projects($access);
        $members = $this->members($access);
        $teams = DB::table('backtask_teams')->where('workspace_id',$access->workspace->id)->orderBy('name_key')->get(['id','name','description']);
        $map = [];
        foreach (['member'=>$members,'project'=>$projects] as $kind=>$visible) {
            $map[$kind] = DB::table('backtask_team_'.$kind.'s')->whereIn('team_id',$teams->pluck('id'))
                ->whereIn($kind.'_id',$visible->keys())->get()->groupBy('team_id');
        }
        foreach ($teams as $team) {
            foreach (['member','project'] as $kind) $team->{$kind.'s'} = ($map[$kind][$team->id] ?? collect())->pluck($kind.'_id');
        }
        return response()->json(['teams'=>$teams,'members'=>$members->values()->map(fn($m)=>['id'=>$m->id,'name'=>$m->name]),
            'projects'=>$projects->values()]);
    }

    private function selection(string $required, string $team): array
    {
        return DB::table('backtask_team_'.$required.'s')->where('team_id',$team)->pluck($required.'_id')->all();
    }

    private function syncLinks(string $team, string $kind, array $before, array $after): void
    {
        $table = DB::table('backtask_team_'.$kind.'s');
        (clone $table)->where('team_id',$team)->whereIn($kind.'_id',array_values(array_diff($before,$after)))->delete();
        foreach (array_diff($after,$before) as $id) $table->insert(['team_id'=>$team,$kind.'_id'=>$id]);
    }

    private function reconcile(WorkspaceAccess $access,array $beforeMembers,array $beforeProjects,array $afterMembers,array $afterProjects,Collection $allowed): void
    {
        $workspace = $access->workspace->id;
        $actor = $access->user->id;
        foreach ($beforeProjects as $project) foreach ($beforeMembers as $member) {
            if (!in_array($project,$afterProjects,true) || !in_array($member,$afterMembers,true)) TeamMembership::release($workspace,$project,$member,$actor);
        }
        foreach ($afterProjects as $project) foreach ($afterMembers as $member) {
            if (!in_array($project,$beforeProjects,true) || !in_array($member,$beforeMembers,true)) TeamMembership::grant($workspace,$project,$member,$allowed[$member]->role,$actor);
        }
    }

    public function save(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $access = $this->access($request,true);
            $workspace = $access->workspace->id;
            $team = $request->route('team');
            $input = $request->validate(['name'=>'required|string|max:150','description'=>'nullable|string|max:2000',
                'members'=>'present|array|list|max:500','members.*'=>'required|uuid|distinct','projects'=>'present|array|list|max:100','projects.*'=>'required|uuid|distinct']);
            $rows = DB::table('backtask_teams')->where('workspace_id',$workspace);
            if ($team) abort_unless((clone $rows)->where('id',$team)->exists(),404);
            $id = $team ?? (string) Str::uuid();
            $name = trim($input['name']);
            abort_if($name === '',422);
            $data = ['name'=>$name,'name_key'=>mb_strtolower($name),'description'=>$input['description'] ?? '','updated_at'=>now()];
            abort_if((clone $rows)->where('id','<>',$id)->where('name_key',$data['name_key'])->exists(),409);
            $members = $this->members($access);
            $projects = $this->projects($access);
            $oldMembers = $this->selection('member',$id);
            $oldProjects = $this->selection('project',$id);
            abort_if(array_diff($input['members'],$members->keys()->all()) || array_diff($input['projects'],$projects->keys()->all()),404);
            // A change to the team can grant access to every linked project. Check the original scope as well.
            abort_if(array_diff($oldProjects,$projects->keys()->all()),403);
            if ($team) $rows->where('id',$id)->update($data);
            else $rows->insert($data + ['id'=>$id,'workspace_id'=>$workspace,'created_at'=>now()]);
            $this->syncLinks($id,'member',$oldMembers,$input['members']);
            $this->syncLinks($id,'project',$oldProjects,$input['projects']);
            $this->reconcile($access,$oldMembers,$oldProjects,$input['members'],$input['projects'],$members);
            return response()->json(['id'=>$id],$team ? 200 : 201);
        },3);
    }

    public function delete(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $access = $this->access($request,true);
            $id = $request->route('team');
            $team = DB::table('backtask_teams')->where('workspace_id',$access->workspace->id)->where('id',$id);
            abort_unless($team->exists(),404);
            $members = $this->selection('member',$id);
            $projects = $this->selection('project',$id);
            abort_if(array_diff($projects,$this->projects($access)->keys()->all()),403);
            $team->delete();
            $this->reconcile($access,$members,$projects,[],[],collect());
            return response()->noContent();
        },3);
    }
}
