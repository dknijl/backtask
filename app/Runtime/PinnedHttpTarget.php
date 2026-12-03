<?php

namespace App\Runtime;

use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\IpUtils;

final readonly class PinnedHttpTarget
{
    private function __construct(public string $url, public string $connectTo) {}

    public static function resolve(string $url, array $allowedHosts, array $allowedIps): self
    {
        $uri = new Uri($url);
        $scheme = $uri->getScheme();
        $host = trim($uri->getHost(), '[]');
        if (!in_array($scheme, ['http', 'https'], true) || !($host && (
            filter_var($host, FILTER_VALIDATE_IP) || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        ))) {
            throw new InvalidArgumentException('Invalid HTTP destination.');
        }
        $port = $uri->getPort() ?? ($scheme === 'https' ? 443 : 80);
        $records = @socket_addrinfo_lookup($host, (string) $port, ['ai_socktype' => SOCK_STREAM]);
        if (!$records) {
            throw new InvalidArgumentException('Cannot resolve HTTP host.');
        }
        $ip = null;
        foreach ($records as $record) {
            $address = socket_addrinfo_explain($record)['ai_addr'];
            $candidate = $address['sin_addr'] ?? $address['sin6_addr'];
            if (!in_array(strtolower($host), $allowedHosts, true) && !IpUtils::checkIp($candidate, $allowedIps)
                && (!filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
                    || IpUtils::isPrivateIp($candidate)
                    || IpUtils::checkIp($candidate, ['224.0.0.0/4', 'ff00::/8', '64:ff9b:1::/48', '64:ff9b::/96', '2002::/16', '2001::/32']))) {
                throw new InvalidArgumentException('HTTP destination is outside the permitted network.');
            }
            $ip ??= $candidate;
        }

        $address = str_contains($ip, ':') ? '['.$ip.']' : $ip;
        // Match every authority for this one curl handle and connect only to the IP just checked.
        return new self((string) $uri->withFragment(''), "::{$address}:{$port}");
    }

}
