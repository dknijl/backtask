<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class HistoryRetentionTest extends NativeDatabaseTestCase
{
    public function test_unfinished_uploads_expire_strictly_after_their_window_and_completed_bytes_are_retained(): void
    {
        $this->restoreDomain();
        $this->travelTo(Carbon::parse('2027-02-01T08:00:00Z'));
        $cutoff = now()->subDays(config('plane.unuploaded_asset_days'));
        $ids = [];
        foreach ([[$cutoff->copy()->subSecond(), false], [$cutoff, false], [$cutoff->copy()->subDay(), true]] as [$created,$uploaded]) {
            $ids[] = $id = (string)Str::uuid();
            DB::table('file_assets')->insert(['id'=>$id, 'created_at'=>$created, 'updated_at'=>$created, 'asset'=>$id.'.txt',
                'size'=>1,'attributes'=>'{}','is_uploaded'=>$uploaded,'is_archived'=>false,'is_deleted'=>false]);
        }
        $this->artisan('plane:prune-history',['kind'=>'uploads'])->assertSuccessful();
        $this->assertDatabaseHas('file_assets',['id'=>$ids[0],'is_deleted'=>true,'deleted_at'=>now()]);
        foreach (array_slice($ids,1) as $id) $this->assertDatabaseHas('file_assets',['id'=>$id,'deleted_at'=>null]);
    }

    public function test_sweeps_preserve_live_delivery_data_and_exactly_twenty_versions_per_parent(): void
    {
        $this->restoreDomain();
        $this->travelTo(Carbon::parse('2027-02-01T08:00:00Z'));
        $issue=DB::table('issues')->first();
        $account=DB::table('users')->value('id');
        $page=DB::table('pages')->value('id');
        foreach ([
            'api'=>['api_activity_logs',14,'created_at',['token_identifier'=>'test','path'=>'/test','method'=>'GET','response_code'=>200]],
            'email'=>['email_notification_logs',7,'sent_at',['entity_name'=>'issue','entity'=>'issue','receiver_id'=>$account,'triggered_by_id'=>$account]],
            'webhooks'=>['webhook_logs',14,'created_at',['webhook'=>(string) Str::uuid(),'workspace_id'=>$issue->workspace_id,'retry_count'=>0]],
        ] as $kind=>[$table,$days,$column,$fields]) {
            $cutoff=now()->subDays($days);
            $old=(string)Str::uuid(); $live=(string)Str::uuid();
            foreach ([[$old,$cutoff],[$live,$cutoff->copy()->addSecond()]] as [$id,$stamp]) {
                DB::table($table)->insert([$column=>$stamp,'id'=>$id]+$fields+['created_at'=>now(),'updated_at'=>now()]);
            }
            if ($kind==='email') {
                $queued=(string)Str::uuid();
                DB::table($table)->insert(['id'=>$queued,'created_at'=>$cutoff,'updated_at'=>$cutoff]+$fields);
            }
            $this->artisan('plane:prune-history',['kind'=>$kind])->assertSuccessful();
            $this->assertDatabaseMissing($table,['id'=>$old]);
            $this->assertDatabaseHas($table,['id'=>$live]);
            if ($kind==='email') $this->assertDatabaseHas($table,['id'=>$queued,'sent_at'=>null]);
        }
        foreach ([
            'descriptions'=>['issue_description_versions',['project_id'=>$issue->project_id,'issue_id'=>$issue->id]],
            'pages'=>['page_versions',['page_id'=>$page,'sub_pages_data'=>'{}']],
        ] as $kind=>[$table,$parent]) {
            $versions=[];
            for ($index=0;$index<22;$index++) {
                $versions[]=$id=(string)Str::uuid();
                $time=now()->subHours(22-$index);
                DB::table($table)->insert($parent+['id'=>$id,'workspace_id'=>$issue->workspace_id,'owned_by_id'=>$account,
                    'last_saved_at'=>$time,'created_at'=>$time,'updated_at'=>$time,'description_html'=>'<p>'.$index.'</p>','description_json'=>'{}']);
            }
            $this->artisan('plane:prune-history',['kind'=>$kind])->assertSuccessful();
            $this->assertDatabaseMissing($table,['id'=>$versions[0]]);
            $this->assertDatabaseMissing($table,['id'=>$versions[1]]);
            $this->assertDatabaseHas($table,['id'=>$versions[2]]);
            $this->artisan('plane:prune-history',['kind'=>$kind])->assertSuccessful();
            self::assertSame(20,DB::table($table)->whereIn('id',$versions)->count());
        }
    }
}
