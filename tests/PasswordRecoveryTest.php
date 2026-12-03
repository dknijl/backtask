<?php

namespace Tests;

use App\Auth\CreateAccount;
use App\Auth\DjangoPassword;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Rewrite\NativeDatabaseTestCase;

final class PasswordRecoveryTest extends NativeDatabaseTestCase
{
    private ArrayTransport $mail;
    private string $id;
    private array $cookie;
    private string $csrf;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('instances')->update(['is_setup_done'=>true]);
        $this->id = CreateAccount::withPassword('reader@example.test', '!old', 'Test', '', '')->id;
        config(['plane_mail.use_instance_settings'=>false, 'instance.flags.EMAIL_HOST'=>'relay.test',
            'plane_mail.defaults.EMAIL_HOST'=>'relay.test', 'plane_mail.defaults.EMAIL_PORT'=>25,
            'plane_mail.defaults.EMAIL_FROM'=>'sender@example.test']);
        $this->mail = new ArrayTransport();
        Mail::extend('smtp', fn () => $this->mail);
        $form = $this->get('/auth/get-csrf-token/')->assertOk();
        $this->csrf = $form->json('csrf_token');
        $this->cookie = ['plane_form_token'=>$form->getCookie('plane_form_token', false)->getValue()];
    }

    private function postForm(string $path, array $fields): TestResponse
    {
        return $this->call('POST', '/auth/'.$path.'/', $fields + ['csrfmiddlewaretoken'=>$this->csrf], $this->cookie);
    }

    private function emailLink(string $email = 'reader@example.test'): array
    {
        $this->postForm('forgot-password', ['email'=>$email])->assertOk();
        $before = $this->mail->messages()->count();
        $this->artisan('queue:work', ['connection'=>'database','--queue'=>'auth-mail','--once'=>true,'--tries'=>1])->assertSuccessful();
        self::assertCount($before+1, $this->mail->messages());
        $message = $this->mail->messages()->last()->getOriginalMessage();
        self::assertSame($email, $message->getTo()[0]->getAddress());
        self::assertSame(1, preg_match('~https?://[^\s]+~', $message->getTextBody(), $matches));
        parse_str(parse_url($matches[0], PHP_URL_QUERY), $fields);
        self::assertSame($email, $fields['email']);
        return $fields;
    }

    private function reset(array $link, string $password = 'fresh Example@A6!!!'): TestResponse
    {
        return $this->postForm('reset-password/'.$link['uidb64'].'/'.$link['token'], ['password'=>$password]);
    }

    public function test_delivered_link_redeems_once_without_disclosing_a_token_in_the_public_response(): void
    {
        $link = $this->emailLink();
        $row = DB::table('laravel_password_reset_tokens')->sole();
        self::assertSame(hash('sha256', $link['token']), $row->token_hash);
        $this->postForm('forgot-password', ['email'=>'reader@example.test'])->assertOk()->assertJsonMissingPath('token');
        $this->assertDatabaseCount('laravel_mail_jobs', 0);
        $this->reset($link, 'abc')->assertRedirectContains('PASSWORD_TOO_WEAK');
        $this->reset($link)->assertRedirectContains('success=True');
        $user = DB::table('users')->where('id', $this->id)->first();
        self::assertTrue(DjangoPassword::matches('fresh Example@A6!!!', $user->password));
        self::assertTrue((bool) $user->is_email_verified);
        self::assertFalse((bool) $user->is_password_autoset);
        $this->reset($link)->assertRedirectContains('INVALID_PASSWORD_TOKEN');
    }

    public function test_rotating_email_password_or_expiry_invalidates_delivered_links(): void
    {
        $first = $this->emailLink();
        $this->travel(61)->seconds();
        $second = $this->emailLink();
        $this->reset($first)->assertRedirectContains('INVALID_PASSWORD_TOKEN');
        DB::table('users')->where('id',$this->id)->update(['email'=>'changed@example.test']);
        $this->reset($second)->assertRedirectContains('INVALID_PASSWORD_TOKEN');
        $third = $this->emailLink('changed@example.test');
        DB::table('users')->where('id',$this->id)->update(['password'=>'!changed']);
        $this->reset($third)->assertRedirectContains('INVALID_PASSWORD_TOKEN');
        $fourth = $this->emailLink('changed@example.test');
        $this->travel(3600)->seconds();
        $this->reset($fourth)->assertRedirectContains('INVALID_PASSWORD_TOKEN');
    }

    public function test_mail_queue_failure_rolls_back_the_token_and_allows_retry(): void
    {
        DB::statement('ALTER TABLE laravel_mail_jobs RENAME TO unavailable_mail_jobs');
        try {
            $this->postForm('forgot-password',['email'=>'reader@example.test'])->assertServerError();
            $this->assertDatabaseCount('laravel_password_reset_tokens', 0);
            $this->assertDatabaseCount('laravel_mail_deliveries', 0);
        } finally {
            DB::statement('ALTER TABLE unavailable_mail_jobs RENAME TO laravel_mail_jobs');
        }
        $this->reset($this->emailLink())->assertRedirectContains('success=True');
    }
}
