<?php

namespace App\WorkItems;

use App\Runtime\PinnedHttpTarget;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;

class PublicLinkReader
{
    /** @return array{url:string,body:string,content_type:string,truncated:bool}|null */
    public function get(string $url, int $limit, float $deadline): ?array
    {
        for ($hop = 0; $hop <= 5; $hop++) {
            if (microtime(true) >= $deadline) return null;
            try {
                $uri = new Uri($url);
                if ($uri->getUserInfo() !== '') return null;
                // Link authors do not inherit a webhook operator’s private-network exceptions.
                $target = PinnedHttpTarget::resolve($url, [], []);
                $remaining = (int)(1000*($deadline-microtime(true)));
                if ($remaining < 1) return null;
                $response = $this->fetch($target,$limit,$remaining);
                if (!$response) return null;
                if ($response['status'] >= 300 && $response['status'] < 400 && $response['location']) {
                    $url = (string)UriResolver::resolve($uri,new Uri($response['location']));
                    continue;
                }
                if ($response['status'] < 200 || $response['status'] >= 300) return null;
                return ['url'=>$url,'body'=>$response['body'],'content_type'=>$response['type'],'truncated'=>$response['truncated']];
            } catch (InvalidArgumentException) {
                return null;
            }
        }
        return null;
    }

    private function fetch(PinnedHttpTarget $target, int $limit, int $remaining): ?array
    {
        $handle = curl_init($target->url);
        $body = $location = '';
        $truncated = false;
        $headerSize = 0;
        curl_setopt_array($handle, [
            CURLOPT_CONNECT_TO=>[$target->connectTo], CURLOPT_PROXY=>'', CURLOPT_PROTOCOLS=>CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT_MS=>min(2000,$remaining), CURLOPT_TIMEOUT_MS=>$remaining,
            CURLOPT_USERAGENT=>'Backtask link preview', CURLOPT_HEADERFUNCTION=>static function ($h,string $line) use (&$headerSize,&$location) {
                $headerSize += strlen($line);
                if ($headerSize > 32768) return 0;
                if (str_starts_with(strtolower($line),'location:')) $location=trim(substr($line,9));
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function ($h,string $chunk) use (&$body,$limit,&$truncated) {
                $room = $limit-strlen($body);
                $body .= substr($chunk,0,$room);
                if (strlen($chunk)>$room) { $truncated=true; return 0; }
                return strlen($chunk);
            },
        ]);
        if (curl_exec($handle) === false && !$truncated) return null;
        $type = strtolower(trim(explode(';',(string)curl_getinfo($handle,CURLINFO_CONTENT_TYPE))[0]));
        return ['status'=>curl_getinfo($handle,CURLINFO_RESPONSE_CODE),'body'=>$body,'location'=>$location,'type'=>$type,'truncated'=>$truncated];
    }
}
