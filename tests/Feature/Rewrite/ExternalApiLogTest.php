<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;

final class ExternalApiLogTest extends NativeDatabaseTestCase
{
    public function test_authenticated_http_status_and_redacted_bodies_reach_the_log_through_a_real_worker_once(): void
    {
        $this->restoreDomain();
        $base='/api/v1/workspaces/rewrite-fixture/projects/00000000-0000-0000-0000-000000000014/';
        $key='fixture-key-owner';
        $this->getJson($base,['X-Api-Key'=>'invalid'])->assertForbidden();
        $this->assertDatabaseCount('laravel_mail_jobs',0);
        $this->getJson($base.'?api_key=other-secret&fields=name',['X-Api-Key'=>$key,'Authorization'=>'Bearer never-save-this'])
            ->assertOk()->assertJsonPath('name','Private');
        $this->postJson($base.'issues/', ['name'=>'','client_secret'=>'do-not-save'],['X-Api-Key'=>$key])->assertStatus(400);
        $this->artisan('queue:work',['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0,'--memory'=>1024])->assertSuccessful();
        $this->assertDatabaseCount('api_activity_logs',2);
        $records=DB::table('api_activity_logs')->orderBy('response_code')->get();
        self::assertSame(200,$records[0]->response_code);
        self::assertSame('GET',$records[0]->method);
        self::assertStringContainsString('Private',$records[0]->response_body);
        self::assertSame(400,$records[1]->response_code);
        self::assertSame($records[0]->token_identifier,$records[1]->token_identifier);
        self::assertSame(64,strlen($records[0]->token_identifier));
        $stored=$records->toJson();
        foreach ([$key,'other-secret','never-save-this','do-not-save'] as $sensitive) self::assertStringNotContainsString($sensitive,$stored);
        self::assertStringContainsString('[REDACTED]',$stored);
    }
}
