<?php

namespace App\Console\Commands;

use App\Mail\SendMembershipMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final class PublishMembershipMail extends Command
{
    protected $signature = 'plane:publish-membership-mail';
    protected $description = 'Publish committed workspace and project membership deliveries';

    public function handle(): int
    {
        // Both the queue insert and the receipt update use the primary DB transaction.
        // Other schedulers may dispatch disjoint rows without waiting on this batch.
        do {
            $count = DB::transaction(function (): int {
                $outbox = DB::table('laravel_membership_deliveries')->where('state', 'pending');
                $ids = (clone $outbox)->orderBy('created_at')->orderBy('id')->limit(100)
                    ->lock('for update skip locked')->pluck('id');
                foreach ($ids as $id) {
                    Queue::connection('database')->pushOn('membership-mail', new SendMembershipMail($id));
                }
                return $ids->isEmpty() ? 0 : $outbox->whereIn('id', $ids)->update(['state' => 'queued']);
            });
        } while ($count === 100);
        return self::SUCCESS;
    }
}
