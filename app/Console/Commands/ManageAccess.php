<?php

namespace App\Console\Commands;

use App\Auth\PlaneUser;
use App\Backtask\TeamMembership;
use App\Workspaces\Projects;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ManageAccess extends Command
{
    protected $signature = 'plane:manage-access {action : activate, workspace, project, or instance-admin} {email}
        {--workspace= : Existing workspace slug} {--project= : Project UUID in this workspace} {--role= : Project role (5, 15 or 20)}';
    protected $description = 'Recover an existing account or its explicitly selected membership from the local console';

    public function handle(): int
    {
        if (config('plane.runtime') !== 'native') return $this->invalid('This command requires the native runtime.');
        $email = mb_strtolower(trim($this->argument('email')));
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) return $this->invalid('Supply an existing account email.');
        try {
            DB::transaction(function () use ($email) {
                $account = PlaneUser::where('email',$email)->where('is_bot',false)->lockForUpdate()->first();
                if (!$account) throw new DomainException('Account not found.');
                match ($this->argument('action')) {
                    'activate' => $this->activate($account),
                    'workspace', 'project' => $this->membership($account),
                    'instance-admin' => $this->instanceAdmin($account),
                    default => throw new DomainException('Choose a supported access action.'),
                };
            },3);
        } catch (DomainException $error) {
            return $this->invalid($error->getMessage());
        }
        $this->info('The requested access is active.');
        return self::SUCCESS;
    }

    private function invalid(string $message): int
    {
        $this->error($message);
        return self::FAILURE;
    }

    private function activate(PlaneUser $account): void
    {
        if ($account->is_active) return;
        $account->forceFill(['is_active'=>true])->save();
        DB::table('laravel_account_notices')->insert(['id'=>(string)Str::uuid(),'kind'=>'activated','recipient'=>$account->email,'site'=>config('plane.web_url')]);
    }

    private function membership(PlaneUser $account): void
    {
        $workspace = DB::table('workspaces')->where('slug',trim((string)$this->option('workspace')))->whereNull('deleted_at')->lockForUpdate()->first();
        if (!$workspace) throw new DomainException('Workspace not found.');
        $row = DB::table('workspace_members')->where('workspace_id',$workspace->id)->where('member_id',$account->id)
            ->whereNull('deleted_at')->lockForUpdate()->first();
        if (!$row) throw new DomainException('Existing workspace membership not found.');
        if ($this->argument('action') === 'workspace') {
            if (!$row->is_active) DB::table('workspace_members')->where('id',$row->id)->update(['is_active'=>true,'updated_at'=>now()]);
            if (!$account->is_active) $this->warn('The account is deactivated. Use the activate action to enable sign in.');
            return;
        }
        if (!$row->is_active || !$account->is_active) throw new DomainException('Project admission requires an active workspace member.');
        $project = $this->option('project');
        $role = filter_var($this->option('role'), FILTER_VALIDATE_INT);
        if (!Str::isUuid($project) || $role === false || !Projects::compatibleMemberRole((int)$row->role,$role)) {
            throw new DomainException('Supply the project UUID and a role compatible with this member’s workspace role.');
        }
        if (!DB::table('projects')->where('id',$project)->where('workspace_id',$workspace->id)->whereNull('deleted_at')->lockForUpdate()->first()) {
            throw new DomainException('Project not found in this workspace.');
        }
        $members = DB::table('project_members')->where('workspace_id',$workspace->id)->where('project_id',$project)->where('member_id',$account->id)->whereNull('deleted_at');
        $previous = (clone $members)->lockForUpdate()->first();
        if ($previous) {
            if ($previous->is_active && (int)$previous->role === 20 && $role !== 20 && !Projects::hasOtherAdmin($workspace->id,$project,$previous->id)) {
                throw new DomainException('The project must retain an administrator.');
            }
            if (!$previous->is_active || $role !== (int)$previous->role) $members->update(['role'=>$role,'is_active'=>true,'updated_at'=>now()]);
            Projects::ensureMemberProperties($workspace->id,$project,$account->id,null);
            TeamMembership::keepDirect($previous->id);
        } else {
            Projects::addMember($workspace->id,$project,$account->id,$role,null);
        }
    }

    private function instanceAdmin(PlaneUser $account): void
    {
        $instance = DB::table('instances')->whereNull('deleted_at')->latest('created_at')->lockForUpdate()->first();
        if (!$instance?->is_setup_done || !$account->is_active) throw new DomainException('Complete instance setup and activate the account first.');
        $admins = DB::table('instance_admins')->where('instance_id',$instance->id)->where('user_id',$account->id)->whereNull('deleted_at');
        $current = (clone $admins)->first();
        if ($current) {
            if ((int)$current->role !== 20 || !$current->is_verified) $admins->update(['role'=>20,'is_verified'=>true,'updated_at'=>now()]);
        } else {
            DB::table('instance_admins')->insert(['id'=>(string)Str::uuid(),'instance_id'=>$instance->id,'user_id'=>$account->id,
                'role'=>20,'is_verified'=>true,'created_at'=>now(),'updated_at'=>now()]);
        }
    }
}
