<?php

namespace Tests\Feature\Rewrite;

use App\Auth\DjangoPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IssueSubscribersTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    public function test_original_axios_csrf_cookie_and_header_are_accepted_only_on_the_configured_origin(): void
    {
        $csrf=$this->getJson('/auth/get-csrf-token/')->assertOk();
        $header=$csrf->getCookie('XSRF-TOKEN',false);
        $this->assertFalse($header->isHttpOnly());
        $this->assertSame($csrf->json('csrf_token'),$header->getValue());
        $cookies=['plane_form_token'=>$csrf->getCookie('plane_form_token',false)->getValue()];
        $headers=['HTTP_ORIGIN'=>'http://localhost','HTTP_X_XSRF_TOKEN'=>$header->getValue(),'HTTP_ACCEPT'=>'application/json'];
        $this->call('POST','/auth/email-check/',[], $cookies,[], $headers)->assertStatus(400);
        $headers['HTTP_ORIGIN']='https://untrusted.example';
        $this->call('POST','/auth/email-check/',[], $cookies,[], $headers)->assertForbidden();
        $headers['HTTP_ORIGIN']='http://localhost';
        $headers['HTTP_X_XSRF_TOKEN']='invalid';
        $this->call('POST','/auth/email-check/',[], $cookies,[], $headers)->assertForbidden();
    }

    public function test_active_project_subscribers_visibility_status_and_management(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        DB::table('users')->where('email','guest@example.test')->update(['password' => DjangoPassword::encode('synthetic-fixture-password')]);
        $project = '00000000-0000-0000-0000-000000000014';
        $base = '/api/workspaces/rewrite-fixture/projects/'.$project.'/issues/';
        $owner = $this->loginFixtureAccount('owner@example.test');
        $guest = $this->loginFixtureAccount('guest@example.test');
        $send = function (array $account, string $method, string $path, array $data = []) {
            $this->refreshApplication();
            return $this->call($method,$path,$data,$account[0],[],['HTTP_X_CSRFTOKEN'=>$account[1],'HTTP_ACCEPT'=>'application/json']);
        };
        $guestId = DB::table('users')->where('email','guest@example.test')->value('id');
        $ownerId = DB::table('users')->where('email','owner@example.test')->value('id');
        $id = $send($owner,'POST',$base,['name'=>'Subscription candidate'])->assertCreated()->json('id');
        $url = $base.$id.'/';
        $list = $url.'issue-subscribers/';
        $send($owner,'GET',$url)->assertOk()->assertJsonPath('is_subscribed',true);
        $send($guest,'GET',$list)->assertNotFound();
        $send($owner,'POST',$list,['subscriber'=>$guestId])->assertStatus(400);
        $send($owner,'POST',$list,['subscriber'=>(string)Str::uuid()])->assertStatus(400);
        DB::table('issues')->where('id',$id)->update(['created_by_id'=>$guestId]);
        $rows = $send($owner,'GET',$list)->assertOk()->json();
        $this->assertSame(true,collect($rows)->firstWhere('member.id',$ownerId)['is_subscribed']);
        $this->assertSame(false,collect($rows)->firstWhere('member.id',$guestId)['is_subscribed']);
        $this->assertArrayNotHasKey('email',collect($rows)->firstWhere('member.id',$ownerId)['member']);
        $send($owner,'POST',$list,['subscriber'=>$guestId])->assertCreated()->assertJsonPath('subscriber',$guestId);
        $send($owner,'POST',$list,['subscriber'=>$guestId])->assertStatus(400);
        $send($guest,'GET',$url.'subscribe/')->assertJsonPath('subscribed',true);
        $send($guest,'DELETE',$list.$ownerId.'/')->assertForbidden();
        $send($owner,'DELETE',$list.$guestId.'/')->assertNoContent();
        $send($guest,'GET',$url.'subscribe/')->assertJsonPath('subscribed',false);
        $send($guest,'POST',$url.'subscribe/')->assertCreated();
        $send($guest,'DELETE',$url.'subscribe/')->assertNoContent();
        DB::table('project_members')->where('project_id',$project)->where('member_id',$guestId)->update(['is_active'=>false]);
        $send($owner,'GET',$list)->assertOk()->assertJsonMissing(['id'=>$guestId]);
        $send($owner,'POST',$list,['subscriber'=>$guestId])->assertStatus(400);
        $send($guest,'GET',$url.'subscribe/')->assertForbidden();
        $send($guest,'GET',$list)->assertForbidden();
    }
}
