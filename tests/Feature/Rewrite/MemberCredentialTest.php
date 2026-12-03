<?php

namespace Tests\Feature\Rewrite;

use App\Auth\DjangoPassword;
use Tests\ReadsQueuedAuthMail;
use Illuminate\Support\Facades\DB;

final class MemberCredentialTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;
    use ReadsQueuedAuthMail;

    public function test_email_proof_is_bound_to_the_member_and_target_and_revokes_the_old_session(): void
    {
        $member = $this->actor('first@example.test');
        $other = $this->actor('second@example.test');
        $endpoint = '/api/users/me/email/';
        $target = ['email'=>'new@example.test'];
        $this->requestAs($member,'POST',$endpoint.'generate-code/',$target)->assertOk()->assertJsonMissingPath('code');
        $proof = $this->lastQueuedAuthMail()['code'];
        $this->requestAs($other,'PATCH',$endpoint,$target+['code'=>$proof])->assertBadRequest();
        $this->requestAs($member,'PATCH',$endpoint,['email'=>'another@example.test','code'=>$proof])->assertBadRequest();
        $this->requestAs($member,'PATCH',$endpoint,$target+['code'=>$proof])->assertOk()->assertJsonPath('email',$target['email']);
        $this->requestAs($member,'GET','/api/users/me/')->assertUnauthorized();
        $this->assertDatabaseHas('users',['id'=>$other[0],'email'=>'second@example.test']);
        $this->assertDatabaseCount('laravel_email_changes',0);
        $this->assertDatabaseCount('laravel_mail_jobs',3);
    }

    public function test_email_proof_expires_after_ten_minutes_or_five_wrong_attempts(): void
    {
        $member = $this->actor('person@example.test');
        $endpoint = '/api/users/me/email/';
        $target = ['email'=>'next@example.test'];
        $this->requestAs($member,'POST',$endpoint.'generate-code/',$target)->assertOk();
        $old = $this->lastQueuedAuthMail()['code'];
        $this->travel(11)->minutes();
        $this->requestAs($member,'PATCH',$endpoint,$target+['code'=>$old])->assertBadRequest();
        $this->requestAs($member,'POST',$endpoint.'generate-code/',$target)->assertOk();
        $proof = $this->lastQueuedAuthMail()['code'];
        for ($i=0;$i<5;$i++) {
            $this->requestAs($member,'PATCH',$endpoint,$target+['code'=>'000000'])->assertBadRequest();
        }
        $this->requestAs($member,'PATCH',$endpoint,$target+['code'=>$proof])->assertBadRequest();
        $this->assertDatabaseCount('laravel_email_changes',0);
    }

    public function test_initial_password_rotates_the_cookie_and_operator_reset_invalidates_the_successor(): void
    {
        $member = $this->actor('person@example.test');
        DB::table('users')->where('id',$member[0])->update(['is_password_autoset'=>true]);
        $password = 'Native-account-3!ruby*seahorse';
        $operator = 'Replaced-account-4.quartz!salmon';
        $reply = $this->requestAs($member,'POST','/auth/set-password/',['password'=>$password])->assertOk();
        $this->requestAs($member,'GET','/api/users/me/')->assertUnauthorized();
        $member[1]['plane_user_session'] = $reply->getCookie('plane_user_session',false)->getValue();
        $this->requestAs($member,'GET','/api/users/me/')->assertOk();
        $this->requestAs($member,'POST','/auth/set-password/',['password'=>$password])->assertJsonPath('error_message','PASSWORD_ALREADY_SET');
        $this->requestAs($member,'POST','/auth/change-password/',['old_password'=>'incorrect','new_password'=>$operator])
            ->assertJsonPath('error_message','INCORRECT_OLD_PASSWORD');
        $this->artisan('plane:reset-password',['email'=>'person@example.test'])
            ->expectsQuestion('New password',$operator)->expectsQuestion('Confirm new password',$operator)->assertSuccessful();
        $this->requestAs($member,'GET','/api/users/me/')->assertUnauthorized();
        self::assertTrue(DjangoPassword::matches($operator,DB::table('users')->where('id',$member[0])->value('password')));
    }
}
