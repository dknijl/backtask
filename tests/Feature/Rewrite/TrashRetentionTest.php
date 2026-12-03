<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class TrashRetentionTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    public function test_issue_and_wiki_share_an_inclusive_recovery_deadline_and_refuse_late_restore_before_the_sweep(): void
    {
        $this->restoreDomain();
        $now = Carbon::now('UTC')->startOfSecond();
        $this->travelTo($now);
        DB::table('instances')->update(['is_setup_done'=>true]);
        [$cookies,$token] = $this->loginFixtureAccount('owner@example.test');
        $issue = DB::table('issues')->first();
        DB::table('backtask_workspace_modes')->updateOrInsert(['workspace_id'=>$issue->workspace_id],['enabled'=>true]);
        $base = '/api/workspaces/rewrite-fixture/projects/'.$issue->project_id.'/';
        $send = function (string $method, string $path, array $fields = []) use ($base,$cookies,$token) {
            $this->refreshApplication();
            return $this->call($method,$base.$path,$fields,$cookies,[],['HTTP_X_CSRFTOKEN'=>$token,'HTTP_ACCEPT'=>'application/json']);
        };
        $page = $send('POST','wiki/', ['title'=>'Deadline','body'=>'Keep the original'])->assertCreated()->json('id');
        $send('DELETE','wiki/'.$page.'/', ['base_version'=>1])->assertNoContent();
        $send('DELETE','issues/'.$issue->id.'/')->assertNoContent();
        $cutoff = $now->copy()->subDays(config('plane.trash_days'));
        foreach (['issues'=>$issue->id,'backtask_wiki_pages'=>$page] as $table=>$id) DB::table($table)->where('id',$id)->update(['deleted_at'=>$cutoff]);
        $send('GET','issue-actions/trash/')->assertOk()->assertJsonPath('0.may_restore',true)->assertJsonPath('0.recoverable_until',$now->toISOString());
        $send('GET','wiki/?deleted=1')->assertOk()->assertJsonPath('pages.0.may_restore',true)->assertJsonPath('pages.0.recoverable_until',$now->toISOString());
        $this->travelTo($now->copy()->addSecond());
        $send('GET','issue-actions/trash/')->assertJsonPath('0.may_restore',false);
        $send('GET','wiki/?deleted=1')->assertJsonPath('pages.0.may_restore',false);
        $send('POST','issue-actions/'.$issue->id.'/restore/')->assertStatus(410);
        $send('POST','wiki/'.$page.'/restore/', ['base_version'=>2])->assertStatus(410);
        $this->travelTo($now);
        $send('POST','issue-actions/'.$issue->id.'/restore/')->assertOk();
        $send('POST','wiki/'.$page.'/restore/', ['base_version'=>2])->assertOk()->assertJsonPath('body','Keep the original');
    }

    public function test_an_unknown_extension_fk_protects_its_row_without_interrupting_other_records(): void
    {
        $this->restoreDomain();
        $issue = DB::table('issues')->first();
        $other = (string)Str::uuid();
        $expired = now('UTC')->subDays(61)->format('Y-m-d H:i:s');
        DB::table('issues')->insert(array_replace((array)$issue,['id'=>$other,'sequence_id'=>40,'deleted_at'=>$expired]));
        // Offset syntax from the archived PostgreSQL dump is also accepted by the local fixture reader.
        DB::table('issues')->where('id',$issue->id)->update(['deleted_at'=>$expired.'+00']);
        DB::statement('create table retention_extension (issue_id uuid references issues(id))');
        DB::table('retention_extension')->insert(['issue_id'=>$issue->id]);
        $this->artisan('plane:prune-trash')->assertSuccessful();
        $this->assertDatabaseHas('issues',['id'=>$issue->id]);
        $this->assertDatabaseMissing('issues',['id'=>$other]);
        DB::table('retention_extension')->delete();
        $this->artisan('plane:prune-trash')->assertSuccessful();
        $this->assertDatabaseMissing('issues',['id'=>$issue->id]);
    }

    public function test_expired_project_removes_owned_wiki_files_but_protects_recently_removed_pages_until_their_own_deadline(): void
    {
        $this->restoreDomain();
        $this->travelTo(Carbon::parse('2027-03-01T00:00:00Z'));
        $project=DB::table('projects')->orderBy('id')->first();
        $other=DB::table('projects')->where('id','!=',$project->id)->first();
        $owner=DB::table('users')->value('id');
        $page=(string)Str::uuid();$asset=(string)Str::uuid();$file=(string)Str::uuid();
        $old=now()->subDays(61);
        DB::table('backtask_wiki_pages')->insert(['id'=>$page,'workspace_id'=>$project->workspace_id,'project_id'=>$project->id,
            'title'=>'Old wiki','body'=>'body','tags'=>'[]','visibility'=>'project','version'=>1,'created_by'=>$owner,'updated_by'=>$owner,
            'created_at'=>$old,'updated_at'=>now(),'deleted_at'=>now()->subDay()]);
        DB::table('backtask_wiki_versions')->insert(['page_id'=>$page,'version'=>1,'snapshot'=>'{}','created_by'=>$owner,'created_at'=>$old]);
        DB::table('backtask_wiki_attachments')->insert(['id'=>$asset,'page_id'=>$page,'name'=>'old.txt','mime_type'=>'text/plain','size'=>3,'created_by'=>$owner,'created_at'=>$old]);
        DB::table('backtask_shared_files')->insert(['id'=>$file,'project_id'=>$project->id,'parent_id'=>(string)Str::uuid(),'kind'=>'file','name'=>'shared','name_key'=>'shared',
            'mime_type'=>'text/plain','size'=>3,'created_by_id'=>$owner,'created_at'=>$old,'updated_at'=>$old]);
        $keys=['backtask-wiki/'.$project->workspace_id.'/'.$project->id.'/'.$page.'/'.$asset,'backtask/files/'.$project->id.'/'.$file];
        foreach ($keys as $key) Storage::disk('assets')->put($key,'old');
        DB::table('projects')->where('id',$project->id)->update(['deleted_at'=>$old]);
        $this->artisan('plane:prune-trash')->assertSuccessful();
        $this->assertDatabaseHas('projects',['id'=>$project->id]);
        $this->assertDatabaseHas('backtask_wiki_versions',['page_id'=>$page]);
        DB::table('backtask_wiki_pages')->where('id',$page)->update(['deleted_at'=>$old]);
        $this->artisan('plane:prune-trash')->assertSuccessful();
        $this->assertDatabaseMissing('backtask_wiki_pages',['id'=>$page]);
        $this->assertDatabaseMissing('projects',['id'=>$project->id]);
        $this->assertDatabaseHas('projects',['id'=>$other->id,'deleted_at'=>null]);
        $this->artisan('queue:work',['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0,'--memory'=>1024])->assertSuccessful();
        foreach ($keys as $key) Storage::disk('assets')->assertMissing($key);
    }

    public function test_expired_issue_is_purged_with_owned_data_while_live_children_references_and_recent_trash_survive(): void
    {
        $this->restoreDomain();
        $this->travelTo(Carbon::parse('2027-03-01T00:00:00Z'));
        $issue=DB::table('issues')->first();
        $scope=['workspace_id'=>$issue->workspace_id,'project_id'=>$issue->project_id];
        $deadline=now()->subDays(60);
        $old=$deadline->copy()->subSecond();
        $child=(string)Str::uuid();
        $recent=(string)Str::uuid();
        foreach ([[$child,2,null,$issue->id],[$recent,3,$deadline,null]] as [$id,$seq,$deleted,$parent]) {
            DB::table('issues')->insert(array_replace((array)$issue,['id'=>$id,'sequence_id'=>$seq,'parent_id'=>$parent,'deleted_at'=>$deleted]));
        }
        DB::table('issues')->where('id',$issue->id)->update(['deleted_at'=>$old]);
        DB::table('backtask_issue_recoveries')->insert(['issue_id'=>$issue->id,'snapshot'=>'{}']);
        $note=(string)Str::uuid();
        DB::table('issue_comments')->insert($scope+['id'=>$note,'issue_id'=>$issue->id,'comment_stripped'=>'gone','comment_html'=>'<p>gone</p>',
            'comment_json'=>'{}','attachments'=>'{}','access'=>'INTERNAL','created_at'=>$old,'updated_at'=>$old]);
        $key=$issue->workspace_id.'/discarded.png';
        Storage::disk('assets')->put($key,'expired');
        DB::table('file_assets')->insert($scope+['id'=>(string)Str::uuid(),'issue_id'=>$issue->id,'asset'=>$key,'attributes'=>'{}','is_uploaded'=>true,
            'is_archived'=>false,'is_deleted'=>false,'size'=>7,'created_at'=>$old,'updated_at'=>$old]);
        DB::table('states')->where('id',$issue->state_id)->update(['deleted_at'=>$old]);
        $this->artisan('plane:prune-trash',['--dry-run'=>true])->assertSuccessful();
        $this->assertDatabaseHas('issues',['id'=>$issue->id]);
        $this->artisan('plane:prune-trash')->assertSuccessful();
        $this->assertDatabaseMissing('issues',['id'=>$issue->id]);
        $this->assertDatabaseMissing('issue_comments',['id'=>$note]);
        $this->assertDatabaseMissing('backtask_issue_recoveries',['issue_id'=>$issue->id]);
        $this->assertDatabaseHas('issues',['id'=>$child,'parent_id'=>null,'deleted_at'=>null]);
        $this->assertDatabaseHas('issues',['id'=>$recent]);
        $this->assertDatabaseHas('states',['id'=>$issue->state_id]);
        $this->assertDatabaseHas('issue_sequences',$scope+['sequence'=>1,'issue_id'=>null]);
        $this->artisan('queue:work',['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0,'--memory'=>1024])->assertSuccessful();
        Storage::disk('assets')->assertMissing($key);
        $this->artisan('plane:prune-trash')->assertSuccessful();
    }
}
