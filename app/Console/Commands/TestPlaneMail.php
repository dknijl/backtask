<?php

namespace App\Console\Commands;

use App\Mail\PlaneSmtp;
use Illuminate\Console\Command;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final class TestPlaneMail extends Command
{
    protected $signature = 'plane:test-email {email : Destination for one test message}';
    protected $description = 'Send a test message using the current Plane SMTP settings';

    public function handle(): int
    {
        $recipient = trim($this->argument('email'));
        if (config('plane.runtime') !== 'native' || !filter_var($recipient,FILTER_VALIDATE_EMAIL)) {
            $this->error('Supply a valid recipient in the native runtime.');
            return self::FAILURE;
        }
        try {
            PlaneSmtp::sendTest($recipient);
        } catch (\RuntimeException|\InvalidArgumentException|TransportExceptionInterface) {
            $this->error('The SMTP server did not confirm delivery. Check the configured sender, relay and TLS settings.');
            return self::FAILURE;
        }
        $this->info('The SMTP server accepted the test message.');
        return self::SUCCESS;
    }
}
