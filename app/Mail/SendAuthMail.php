<?php

namespace App\Mail;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Message;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;

final class SendAuthMail implements ShouldQueue, ShouldBeEncrypted
{
    use InteractsWithQueue;

    public int $tries = 3;
    public array $backoff = [5, 30];

    public function __construct(private string $id, private array $data) {}

    public function handle(): void
    {
        $delivery = DB::table('laravel_mail_deliveries')->where('id', $this->id)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
        $receipt = (clone $delivery)->first();
        $state = $receipt?->state;
        if ($state === null || $state === 'sent') {
            return;
        }
        if ($state === 'sending') {
            $this->fail(new RuntimeException('Confirm SMTP delivery before replaying receipt '.$this->id));
            return;
        }
        $config = PlaneSmtp::configuration();
        $sender = Address::create($config['sender']);
        $mailer = Mail::build($config);
        [$subject, $text] = match ($this->data['kind']) {
            'email-code' => ['Verify your new email address', 'Your verification code is '.$this->data['code'].'.'],
            'activated' => ['Your Backtask account has been activated', 'Your account is active. View your profile: '.rtrim($this->data['site'], '/').'/profile'],
            'deactivated' => ['Your Backtask account has been deactivated', 'Your account has been deactivated. Backtask sign-in: '.rtrim($this->data['site'], '/').'/login'],
            'webhook-deactivated' => ['Your Backtask webhook has been deactivated', 'Repeated connection attempts failed. Review the webhook: '.$this->data['site']],
            'email-changed' => ['Backtask email address successfully updated', 'The email address on your Backtask account has changed.'],
            'magic' => ['Your unique Backtask login code is '.$this->data['code'], 'Your Backtask login code is '.$this->data['code'].'.'],
            'reset' => ['A new password to your Backtask account has been requested',
                'Reset your Backtask password: '.rtrim($this->data['site'], '/').'/accounts/reset-password/?'.http_build_query([
                    'uidb64' => $this->data['uidb64'], 'token' => $this->data['token'], 'email' => $this->data['to'],
                ], '', '&', PHP_QUERY_RFC3986)],
        };
        // Connect, negotiate TLS and authenticate before claiming a possible SMTP delivery.
        PlaneSmtp::connect($mailer, $this->id);
        if (!(clone $delivery)->where('state', 'queued')->update(['state' => 'sending'])) {
            return;
        }
        try {
            $mailer->raw($text, function (Message $message) use ($sender, $subject) {
                $message->from($sender->getAddress(), $sender->getName())->to($this->data['to'])->subject($subject);
                $message->getSymfonyMessage()->getHeaders()->addIdHeader('Message-ID', $this->id.'@plane.local');
            });
        } catch (TransportExceptionInterface $exception) {
            if (PlaneSmtp::explicitlyDeclined($exception)) {
                $delivery->update(['state' => 'queued']);
                throw new RuntimeException('SMTP relay declined receipt '.$this->id);
            }
            // The relay may have accepted DATA just before a connection was lost.
            $this->fail(new RuntimeException('Confirm SMTP delivery before replaying receipt '.$this->id));
            return;
        }
        $delivery->update(['state' => 'sent', 'expires_at' => $receipt->expires_at ?? now()->addDay()]);
    }
}
