<?php

namespace App\Backtask;

use App\Mail\PlaneSmtp;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Message;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;

final class SendWikiMail implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 3;
    public array $backoff = [5,30];

    public function __construct(public readonly string $receiptId) {}

    public function handle(): void
    {
        $receipts=DB::table('backtask_wiki_deliveries')->where('id',$this->receiptId);
        $receipt=(clone $receipts)->first();
        if (!$receipt || in_array($receipt->state,['sent','obsolete'],true)) {
            return;
        }
        if ($receipt->state==='sending') {
            $this->fail(new RuntimeException('Check Wiki SMTP receipt '.$receipt->id.' before retry.'));
            return;
        }
        $queued=(clone $receipts)->where('state','queued');
        if (!($message=WikiMail::message($receipt))) {
            $queued->update(['state'=>'obsolete']);
            return;
        }
        $options=PlaneSmtp::configuration();
        $sender=Address::create($options['sender']);
        $mailer=Mail::build($options);
        PlaneSmtp::connect($mailer,$receipt->id);
        if (!($message=WikiMail::message($receipt))) {
            $queued->update(['state'=>'obsolete']);
            return;
        }
        if (!$queued->update(['state'=>'sending'])) {
            return;
        }
        try {
            $mailer->raw($message['title']."\n".$message['url'],function(Message $mail) use($message,$sender,$receipt) {
                $mail->from($sender->getAddress(),$sender->getName())->to($message['to'])->subject($message['subject']);
                $mail->getSymfonyMessage()->getHeaders()->addIdHeader('Message-ID',$receipt->id.'@plane.local');
            });
        } catch (TransportExceptionInterface $failure) {
            if (PlaneSmtp::explicitlyDeclined($failure)) {
                $receipts->update(['state'=>'queued']);
                throw new RuntimeException('SMTP declined Wiki receipt '.$receipt->id);
            }
            $this->fail(new RuntimeException('Check Wiki SMTP receipt '.$receipt->id.' before retry.'));
            return;
        }
        $receipts->where('state','sending')->update(['state'=>'sent']);
    }
}
