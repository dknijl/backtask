<?php

namespace App\Mail;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Message;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;

final class SendIssueDigest implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 3;
    public array $backoff = [5, 30];

    public function __construct(public readonly string $receiptId) {}

    public function handle(): void
    {
        $records = DB::table('laravel_digest_deliveries')->where('id', $this->receiptId);
        $receipt = (clone $records)->first();
        if (!$receipt || in_array($receipt->state, ['sent', 'obsolete'], true)) {
            return;
        }
        if ($receipt->state === 'sending') {
            $this->fail(new RuntimeException('Confirm SMTP delivery before retrying digest '.$this->receiptId));
            return;
        }
        $message = IssueDigest::message($receipt);
        $queued = (clone $records)->where('state', 'queued');
        if (!$message) {
            $queued->update(['state' => 'obsolete', 'finished_at' => now()]);
            return;
        }
        $config = PlaneSmtp::configuration();
        $sender = Address::create($config['sender']);
        $mailer = Mail::build($config);
        PlaneSmtp::connect($mailer, $this->receiptId);
        $claimed = DB::transaction(function () use ($message, $queued): bool {
            if (!$queued->update(['state' => 'sending'])) {
                return false;
            }
            $items = DB::table('laravel_digest_items')->where('digest_id', $this->receiptId);
            (clone $items)->where('included', true)->update(['included' => false]);
            foreach (array_chunk($message['ids'], 500) as $ids) {
                (clone $items)->whereIn('log_id', $ids)->update(['included' => true]);
            }
            return true;
        });
        if (!$claimed) {
            return;
        }
        try {
            $mailer->html($message['html'], function (Message $mail) use ($message, $sender): void {
                $mail->from($sender->getAddress(), $sender->getName())->to($message['to'])->subject($message['subject']);
                $mail->getSymfonyMessage()->text($message['text'])->getHeaders()->addIdHeader('Message-ID', $this->receiptId.'@plane.local');
            });
        } catch (TransportExceptionInterface $exception) {
            if (PlaneSmtp::explicitlyDeclined($exception)) {
                $records->update(['state' => 'queued']);
                throw new RuntimeException('SMTP relay declined digest '.$this->receiptId);
            }
            $this->fail(new RuntimeException('Confirm SMTP delivery before retrying digest '.$this->receiptId));
            return;
        }
        IssueDigest::confirm($this->receiptId);
    }
}
