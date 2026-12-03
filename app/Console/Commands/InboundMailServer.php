<?php

namespace App\Console\Commands;

use App\Backtask\InboundIssueMail;
use Illuminate\Console\Command;

final class InboundMailServer extends Command
{
    protected $signature='plane:inbound-mail {--port=2525 : Loopback SMTP submission port}';
    protected $description='Accept authenticated issue mail from a local SMTP client';

    public function handle(): int
    {
        $port=filter_var($this->option('port'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
        if (config('plane.runtime')!=='native' || !$port) return self::FAILURE;
        $listener=@stream_socket_server('tcp://127.0.0.1:'.$port,$errno,$error);
        if (!$listener) {
            $this->error('Unable to open the loopback SMTP port.');
            return self::FAILURE;
        }
        $this->info('Issue mail listening at 127.0.0.1:'.$port);
        while ($client=@stream_socket_accept($listener,-1)) {
            try {
                stream_set_timeout($client,15);
                $this->session($client);
            } catch (\Throwable $e) {
                // Messages and SMTP credentials stay out of application / supervisor logs.
                $this->warn('Issue mail submission failed ('.get_class($e).').');
                @fwrite($client,"451 4.3.0 Temporary submission error\r\n");
            } finally {
                fclose($client);
            }
        }
        fclose($listener);
        return self::SUCCESS;
    }

    private function session($client): void
    {
        $reply=static fn(string $text)=>fwrite($client,$text."\r\n");
        $reply('220 plane.local ESMTP');
        $deadline=microtime(true)+60;
        $hello=false;
        $identity=$key=$sender=$recipient=null;
        $attempts=0;
        while (microtime(true)<$deadline && ($line=fgets($client,1026))!==false) {
            if (!str_ends_with($line,"\n")) return;
            $line=rtrim($line,"\r\n");
            if (preg_match('/^(?:EHLO|HELO) [^\s]+$/iD',$line)) {
                $hello=true;
                $identity=$key=$sender=$recipient=null;
                $reply("250-plane.local\r\n250-SIZE ".InboundIssueMail::MAX_BYTES."\r\n250-8BITMIME\r\n250 AUTH PLAIN");
            } elseif (strcasecmp($line,'QUIT')===0) {
                $reply('221 2.0.0 Bye');
                return;
            } elseif (strcasecmp($line,'NOOP')===0) {
                $reply('250 2.0.0 OK');
            } elseif (!$hello) {
                $reply('503 5.5.1 EHLO required');
            } elseif (strcasecmp($line,'RSET')===0) {
                $sender=$recipient=null;
                $reply('250 2.0.0 OK');
            } elseif (preg_match('/^AUTH PLAIN(?: ([^\s]+))?$/iD',$line,$matches)) {
                if ($identity || ++$attempts>3) {
                    $reply('503 5.5.1 Authentication unavailable');
                    return;
                }
                if (!isset($matches[1])) {
                    $reply('334 ');
                    $matches[1]=trim((string)fgets($client,1026));
                }
                $parts=explode("\0",base64_decode($matches[1],true)?:'');
                if (count($parts)!==3 || ($parts[0]!=='' && strcasecmp($parts[0],$parts[1])!==0)
                    || !InboundIssueMail::identity($parts[1],$parts[2])) {
                    $reply('535 5.7.8 Authentication failed');
                    continue;
                }
                [, $identity, $key]=$parts;
                $reply('235 2.7.0 Authenticated');
            } elseif (!$identity) {
                $reply('530 5.7.0 Authentication required');
            } elseif (preg_match('/^MAIL FROM:\s*<([^<>\s]+)>(?: SIZE=(\d+))?(?: BODY=8BITMIME)?$/iD',$line,$matches)) {
                $sender=$recipient=null;
                if (strcasecmp($matches[1],$identity)!==0) $reply('553 5.7.1 Sender does not match authentication');
                elseif (isset($matches[2]) && (int)$matches[2]>InboundIssueMail::MAX_BYTES) $reply('552 5.3.4 Message too large');
                else { $sender=$identity; $reply('250 2.1.0 Sender OK'); }
            } elseif (preg_match('/^RCPT TO:\s*<([^<>\s]+)>$/iD',$line,$matches)) {
                if (!$sender || $recipient) $reply('503 5.5.1 One recipient per submission');
                elseif (!InboundIssueMail::exists($matches[1])) $reply('550 5.1.1 Unknown recipient');
                else { $recipient=$matches[1]; $reply('250 2.1.5 Recipient OK'); }
            } elseif (strcasecmp($line,'DATA')===0 && $sender && $recipient) {
                $reply('354 End with <CRLF>.<CRLF>');
                $raw='';
                while (($part=fgets($client,1004))!==false) {
                    if ($part===".\r\n" || $part===".\n") break;
                    if (microtime(true)>=$deadline || !str_ends_with($part,"\n") || strlen($raw)+strlen($part)>InboundIssueMail::MAX_BYTES) {
                        $reply('552 5.3.4 Message or line too large');
                        return;
                    }
                    $raw.=str_starts_with($part,'..')?substr($part,1):$part;
                }
                if ($part===false) return;
                $outcome=app(InboundIssueMail::class)->receive($sender,$key,$recipient,$raw);
                $sender=$recipient=null;
                $reply(match ($outcome) {
                    'accepted','duplicate'=>'250 2.0.0 '.$outcome,
                    'attachment_storage','throttled'=>'451 4.3.0 '.$outcome,
                    default=>'550 5.7.1 '.$outcome,
                });
            } else {
                $reply('503 5.5.1 Unsupported command or sequence');
            }
        }
    }
}
