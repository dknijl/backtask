<?php

namespace Tests\Feature\Rewrite;

use App\Auth\PlaneUser;
use Illuminate\Support\Facades\DB;

final class OperatorMaintenanceTest extends NativeDatabaseTestCase
{
    public function test_account_team_project_and_instance_recovery_each_change_only_the_requested_access(): void
    {
        $this->restoreDomain();
        $email = 'guest@example.test';
        $user = PlaneUser::where('email',$email)->firstOrFail();
        $workspace = DB::table('workspaces')->where('slug','rewrite-fixture')->value('id');
        $project = DB::table('projects')->where('identifier','REF')->value('id');
        $web = DB::table('workspace_members')->where(['workspace_id'=>$workspace,'member_id'=>$user->id]);
        $members = DB::table('project_members')->where(['project_id'=>$project,'member_id'=>$user->id]);
        $user->forceFill(['is_active'=>false])->save();
        $web->update(['is_active'=>false]);
        $members->update(['is_active'=>false]);
        $run = fn ($action, array $options=[]) => $this->artisan('plane:manage-access',['action'=>$action,'email'=>' GUEST@example.test ']+$options);
        $team = ['--workspace'=>'rewrite-fixture'];
        $target = $team+['--project'=>$project];
        $run('workspace',$team)->assertSuccessful();
        $this->assertFalse($user->fresh()->is_active);
        $this->assertFalse((bool)$members->value('is_active'));
        $this->assertTrue((bool)$web->value('is_active'));
        $run('project',$target+['--role'=>5])->assertFailed();
        $run('activate')->assertSuccessful();
        $run('activate')->assertSuccessful();
        $this->assertTrue($user->fresh()->is_active);
        $this->assertDatabaseCount('laravel_account_notices',1);
        $run('project',$target+['--role'=>15])->assertFailed();
        $run('project',['--workspace'=>'another','--project'=>$project,'--role'=>5])->assertFailed();
        $run('project',$target+['--role'=>5])->assertSuccessful();
        $run('project',$target+['--role'=>5])->assertSuccessful();
        $this->assertTrue((bool)$members->value('is_active'));
        $this->assertSame(1,$members->count());
        $this->assertDatabaseHas('project_user_properties',['project_id'=>$project,'user_id'=>$user->id]);
        DB::table('workspace_members')->where('member_id',PlaneUser::where('email','owner@example.test')->value('id'))->update(['role'=>15]);
        $this->artisan('plane:manage-access',['action'=>'project','email'=>'owner@example.test']+$target+['--role'=>15])->assertFailed();
        $run('instance-admin')->assertFailed();
        DB::table('instances')->update(['is_setup_done'=>true]);
        $run('instance-admin')->assertSuccessful();
        $run('instance-admin')->assertSuccessful();
        $this->assertTrue($user->fresh()->mayAdminister(PlaneUser::currentInstance()));
        $this->assertSame(1,DB::table('instance_admins')->where('user_id',$user->id)->count());
    }

    public function test_legacy_superuser_credentials_survive_cutback_without_acquiring_native_team_or_instance_roles(): void
    {
        $args = ['email'=>' Legacy-admin@example.test ','username'=>'recovery-admin'];
        $password = 'D9-Unique-synthetic-legacy-recovery-4G!';
        $this->artisan('plane:create-superuser',$args)->expectsQuestion('New password','weak')
            ->expectsQuestion('Confirm new password','weak')->assertFailed();
        $this->assertDatabaseMissing('users',['email'=>'legacy-admin@example.test']);
        $this->artisan('plane:create-superuser',$args)->expectsQuestion('New password',$password)
            ->expectsQuestion('Confirm new password',$password)->assertSuccessful();
        $user = PlaneUser::where('email','legacy-admin@example.test')->firstOrFail();
        self::assertTrue((bool)$user->is_staff && (bool)$user->is_superuser && $user->is_active);
        self::assertTrue(\App\Auth\DjangoPassword::matches($password,$user->getAuthPassword()));
        self::assertFalse($user->mayAdminister(PlaneUser::currentInstance()));
        $this->assertDatabaseMissing('workspace_members',['member_id'=>$user->id]);
        $this->artisan('plane:create-superuser',$args)->assertFailed();
    }

    public function test_release_slug_requires_deleted_workspace_and_preview_leaves_it_intact(): void
    {
        $this->restoreDomain();
        $query = DB::table('workspaces')->where('slug','rewrite-fixture');
        $id = $query->value('id');
        $args = ['slug'=>'rewrite-fixture'];
        $this->artisan('plane:release-workspace-slug',$args)->assertFailed();
        $removed = now('UTC')->subDay()->startOfSecond();
        $query->update(['deleted_at'=>$removed]);
        $this->artisan('plane:release-workspace-slug',$args+['--dry-run'=>true])->assertSuccessful();
        $this->assertDatabaseHas('workspaces',['id'=>$id,'slug'=>'rewrite-fixture']);
        $this->artisan('plane:release-workspace-slug',$args)->assertSuccessful();
        $this->assertDatabaseHas('workspaces',['id'=>$id,'slug'=>'rewrite-fixture__'.$removed->timestamp,'deleted_at'=>$removed]);
    }
}
