<?php

namespace App\Mail;

use App\Instance\Settings;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Address;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

final class PlaneSmtp
{
    public static function sendTest(string $recipient): void
    {
        $config = self::configuration();
        $sender = Address::create($config['sender']);
        Mail::build($config)->raw('This is a sample email notification sent from Backtask application.',
            static function (Message $message) use ($sender, $recipient): void {
                $message->subject('Email Notification from Backtask')->from($sender->getAddress(), $sender->getName())->to($recipient);
            });
    }

    public static function connect(Mailer $mailer, string $receipt): void
    {
        $transport = $mailer->getSymfonyTransport();
        if ($transport instanceof SmtpTransport) {
            try {
                $transport->start();
            } catch (TransportExceptionInterface) {
                throw new RuntimeException('SMTP connection failed for receipt '.$receipt);
            }
        }
    }

    public static function explicitlyDeclined(TransportExceptionInterface $exception): bool
    {
        return $exception->getCode() >= 400 && $exception->getCode() < 600;
    }

    /** Read settings for each delivery so a change made in Admin takes effect in long-running workers. */
    public static function configuration(): array
    {
        $values = Settings::read(config('plane_mail.defaults'));
        $tls = (string) $values['EMAIL_USE_TLS'] === '1';
        $ssl = (string) $values['EMAIL_USE_SSL'] === '1';
        $port = filter_var($values['EMAIL_PORT'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (!$values['EMAIL_HOST'] || !$port || ($tls && $ssl)) {
            throw new RuntimeException('Invalid Backtask SMTP host, port or TLS mode.');
        }

        return [
            'transport' => 'smtp', 'scheme' => $ssl ? 'smtps' : 'smtp', 'host' => $values['EMAIL_HOST'],
            'port' => $port, 'username' => $values['EMAIL_HOST_USER'], 'password' => $values['EMAIL_HOST_PASSWORD'],
            'auto_tls' => $tls, 'require_tls' => $tls || $ssl, 'timeout' => 15,
            'sender' => $values['EMAIL_FROM'],
        ];
    }
}
