<?php

namespace App\Console\Commands;

use App\Mail\AuthMailQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class PublishAccountNotices extends Command
{
    protected $signature = 'plane:publish-account-notices';
    protected $description = 'Publish committed account activation, deactivation and email changes';

    public function handle(): int
    {
        do {
            $count = DB::transaction(function (): int {
                $pending = DB::table('laravel_account_notices');
                $notices = (clone $pending)->orderBy('created_at')->orderBy('id')->limit(100)
                    ->lock('for update skip locked')->get();
                foreach ($notices as $notice) {
                    $message = ['kind' => $notice->kind, 'to' => $notice->recipient, 'event' => $notice->id];
                    if ($notice->site !== null) {
                        $message['site'] = $notice->site;
                    }
                    AuthMailQueue::enqueue($message);
                }
                return $notices->isEmpty() ? 0 : $pending->whereIn('id', $notices->pluck('id'))->delete();
            });
        } while ($count === 100);

        return self::SUCCESS;
    }
}
