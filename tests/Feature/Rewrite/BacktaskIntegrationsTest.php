<?php

namespace Tests\Feature\Rewrite;

use App\Backtask\InboundIssueMail;
use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class BacktaskIntegrationsTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    protected function refreshApplication(): void
    {
        parent::refreshApplication();
        config(['webhooks.allowed_ips'=>['127.0.0.1/32']]);
    }

    private function provision(): array
    {
        $admin=$this->actor('mail-owner@example.test');
        $member=$this->actor('mail-writer@example.test');
        $root='/api/workspaces/mail-team/';
        $workspace=$this->requestAs($admin,'POST','/api/workspaces/',['slug'=>'mail-team','name'=>'Mail Team'])->assertCreated()->json('id');
        Workspaces::addMember($workspace,$member[0],15,$admin[0]);
        $project=$this->requestAs($admin,'POST',$root.'projects/',['name'=>'Help','identifier'=>'HELP'])->assertCreated()->json('id');
        $other=$this->requestAs($admin,'POST',$root.'projects/',['name'=>'Private','identifier'=>'PRIV'])->assertCreated()->json('id');
        Projects::addMember($workspace,$project,$member[0],15,$admin[0]);
        return [$admin,$member,$root.'projects/'.$project.'/',$root.'projects/'.$other.'/',$project];
    }

    public function test_project_hooks_filter_other_projects_and_hide_credentials_and_delivery_bodies(): void
    {
        [$admin,$member,$project,$other]=$this->provision();
        $hooks=$project.'backtask-integrations/webhooks/';
        $data=['url'=>'http://127.0.0.1:1/private-integration-key?token=hidden','events'=>['issue']];
        $this->requestAs($member,'POST',$hooks,$data)->assertForbidden();
        $created=$this->requestAs($admin,'POST',$hooks,$data)->assertCreated();
        $id=$created->json('id');
        self::assertNotEmpty($created->json('secret'));
        $this->requestAs($admin,'GET',$hooks)->assertDontSee('hidden')->assertDontSee('private-integration-key')->assertDontSee($created->json('secret'));
        $this->requestAs($admin,'GET','/api/workspaces/mail-team/webhooks/'.$id.'/')->assertNotFound();
        $this->requestAs($admin,'POST',$other.'issues/',['name'=>'unrelated'])->assertCreated();
        self::assertSame(0,DB::table('laravel_domain_webhook_deliveries')->where('webhook_id',$id)->count());
        $this->requestAs($admin,'POST',$project.'issues/',['name'=>'private issue body'])->assertCreated();
        self::assertSame(1,DB::table('laravel_domain_webhook_deliveries')->where('webhook_id',$id)->count());
        $this->requestAs($admin,'GET',$hooks.$id.'/history/')->assertJsonPath('queued',1)->assertDontSee('private issue body');
        $this->requestAs($admin,'PATCH','/api/workspaces/mail-team/backtask-mode/',['enabled'=>false])->assertOk();
        $this->requestAs($admin,'POST',$project.'issues/',['name'=>'standard mode'])->assertCreated();
        self::assertSame(1,DB::table('laravel_domain_webhook_deliveries')->where('webhook_id',$id)->count());
        $this->requestAs($admin,'PATCH','/api/workspaces/mail-team/backtask-mode/',['enabled'=>true])->assertOk();
        $this->requestAs($admin,'PATCH',$hooks.$id.'/', ['enabled'=>false])->assertOk();
        $this->artisan('queue:work',['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0,'--memory'=>1024])->assertSuccessful();
        self::assertSame('obsolete',DB::table('laravel_domain_webhook_deliveries')->where('webhook_id',$id)->value('state'));
    }

    public function test_mail_verifies_individual_sender_and_revocation_and_deduplicates_private_attachments(): void
    {
        [$admin,$member,$base,,$project]=$this->provision();
        $api=$base.'backtask-integrations/mailboxes/';
        $data=['name'=>'サポート窓口','senders'=>[$member[0]]];
        $this->requestAs($member,'POST',$api,$data)->assertForbidden();
        $box=$this->requestAs($admin,'POST',$api,$data)->assertCreated()->json();
        $token=$this->requestAs($member,'POST','/api/users/api-tokens/',['label'=>'SMTP'])->assertCreated()->json('token');
        $raw="From: テスト <mail-writer@example.test>\r\nMessage-ID: <fixture-1@example.test>\r\nSubject: =?utf-8?B?".base64_encode('メールから登録')."?=\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=test\r\n\r\n--test\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n手順\r\n--test\r\nContent-Type: text/plain; name=detail.txt\r\nContent-Disposition: attachment; filename=detail.txt\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('添付ファイル原文')."\r\n--test--\r\n";
        $submit=fn($address,$message)=>app(InboundIssueMail::class)->receive('mail-writer@example.test',$token,$address,$message);
        self::assertSame('sender_mismatch',$submit($box['address'],str_replace('<mail-writer@example.test>','<mail-owner@example.test>',$raw)));
        self::assertSame('accepted',$submit($box['address'],$raw));
        $this->requestAs($admin,'PATCH','/api/workspaces/mail-team/backtask-mode/',['enabled'=>false])->assertOk();
        self::assertSame('unknown_recipient',$submit($box['address'],$raw));
        $this->requestAs($admin,'PATCH','/api/workspaces/mail-team/backtask-mode/',['enabled'=>true])->assertOk();
        self::assertSame('duplicate',$submit($box['address'],$raw));
        $issue=DB::table('issues')->where('project_id',$project)->sole();
        self::assertSame('メールから登録',$issue->name);
        $asset=DB::table('file_assets')->where('issue_id',$issue->id)->sole();
        self::assertSame('添付ファイル原文',Storage::disk('assets')->get($asset->asset));
        $history=$this->requestAs($admin,'GET',$api.$box['id'].'/history/')->assertOk()->assertDontSee('添付ファイル原文');
        self::assertCount(3,$history->json());
        $invalid=str_replace(['fixture-1','text/plain; name=detail.txt'],['fixture-2','image/png; name=detail.txt'],$raw);
        self::assertSame('invalid_attachment',$submit($box['address'],$invalid));
        $this->requestAs($admin,'POST',$base.'backtask-attributes/custom-fields/',['name'=>'受付番号','kind'=>'text','required'=>true])->assertCreated();
        self::assertSame('required_custom_field',$submit($box['address'],str_replace('fixture-1','fixture-3',$raw)));
        self::assertSame(1,DB::table('issues')->where('project_id',$project)->count());
        self::assertSame(1,DB::table('file_assets')->where('project_id',$project)->count());
        $new=$this->requestAs($admin,'POST',$api.$box['id'].'/rotate/')->assertOk()->json('address');
        self::assertNotSame($new,$box['address']);
        self::assertSame('unknown_recipient',$submit($box['address'],$raw));
        DB::table('project_members')->where('project_id',$project)->where('member_id',$member[0])->update(['is_active'=>false]);
        self::assertSame('sender_denied',$submit($new,$raw));
        $this->requestAs($admin,'DELETE',$api.$box['id'].'/')->assertNoContent();
        self::assertSame('unknown_recipient',$submit($new,$raw));
    }
}
