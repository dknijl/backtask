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

final class SendMembershipMail implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 3;
    public array $backoff = [5, 30];

    public function __construct(public readonly string $receiptId) {}

    public function handle(): void
    {
        $records = DB::table('laravel_membership_deliveries')->where('id', $this->receiptId);
        $receipt = (clone $records)->first();
        if (!$receipt || in_array($receipt->state, ['sent', 'obsolete'], true)) {
            return;
        }
        if ($receipt->state === 'sending') {
            $this->fail(new RuntimeException('Check SMTP receipt '.$this->receiptId.' before retry.'));
            return;
        }
        $message = MembershipMessage::resolve($receipt);
        $queued = (clone $records)->where('state', 'queued');
        if (!$message) {
            $queued->update(['state' => 'obsolete']);
            return;
        }
        $config = PlaneSmtp::configuration();
        $sender = Address::create($config['sender']);
        $mailer = Mail::build($config);
        PlaneSmtp::connect($mailer, $this->receiptId);
        if (!$queued->update(['state' => 'sending'])) {
            return;
        }
        try {
            $html = '<p>'.e($message['label']).'</p><p><a href="'.e($message['url']).'">'.e($message['url']).'</a></p>';
            $mailer->html($html, function (Message $mail) use ($message, $sender): void {
                $mail->from($sender->getAddress(), $sender->getName())->to($message['to'])->subject($message['subject']);
                $mail->getSymfonyMessage()->text($message['label']."\n\n".$message['url'])
                    ->getHeaders()->addIdHeader('Message-ID', $this->receiptId.'@plane.local');
            });
        } catch (TransportExceptionInterface $exception) {
            if (PlaneSmtp::explicitlyDeclined($exception)) {
                $records->update(['state' => 'queued']);
                throw new RuntimeException('SMTP relay declined receipt '.$this->receiptId);
            }
            $this->fail(new RuntimeException('Check SMTP receipt '.$this->receiptId.' before retry.'));
            return;
        }
        DB::transaction(fn () => MembershipMessage::recordDelivery($receipt, $message));
    }
}
