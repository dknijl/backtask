<?php

namespace Tests;

use App\Mail\SendAuthMail;
use Illuminate\Support\Facades\DB;

trait ReadsQueuedAuthMail
{
    protected function lastQueuedAuthMail(): array
    {
        $row = DB::table('laravel_mail_jobs')->where('queue', 'auth-mail')->orderByDesc('id')->firstOrFail();
        $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        $mail = unserialize(app('encrypter')->decrypt($payload['data']['command']), ['allowed_classes' => [SendAuthMail::class]]);
        return (new \ReflectionProperty(SendAuthMail::class, 'data'))->getValue($mail);
    }
}
