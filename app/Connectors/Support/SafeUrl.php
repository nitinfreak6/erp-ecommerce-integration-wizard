<?php

namespace App\Connectors\Support;

use App\Connectors\ConnectorException;

/**
 * Visitors type the URL of their own system, and our server then calls it.
 * That is a server-side request forgery risk, so every visitor-supplied URL
 * goes through here first: http(s) only, no embedded credentials, and the
 * host must not resolve to a private, loopback or link-local address.
 *
 * The resolved IP is returned so the HTTP client can pin to it
 * (CURLOPT_RESOLVE), which stops DNS-rebinding between check and request.
 */
final class SafeUrl
{
    /**
     * @return array{url:string,scheme:string,host:string,port:int,ip:?string}
     *
     * @throws ConnectorException
     */
    public static function resolve(string $url): array
    {
        $url = trim($url);
        $parts = parse_url($url);

        if ($parts === false || empty($parts['host']) || empty($parts['scheme'])) {
            throw new ConnectorException('Enter a full URL, for example https://yourcompany.example.com');
        }

        $scheme = strtolower($parts['scheme']);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new ConnectorException('The URL must start with https://');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ConnectorException('Remove the username and password from the URL.');
        }

        $local = app()->environment('local', 'testing');
        if ($scheme === 'http' && ! $local) {
            throw new ConnectorException('The URL must use https://');
        }

        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $ip = null;

        if (! $local) {
            $ip = self::publicIpFor($host);
        }

        return [
            'url' => rtrim($scheme.'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? ''), '/'),
            'scheme' => $scheme,
            'host' => $host,
            'port' => (int) $port,
            'ip' => $ip,
        ];
    }

    private static function publicIpFor(string $host): string
    {
        $literal = trim($host, '[]');
        $ips = filter_var($literal, FILTER_VALIDATE_IP) ? [$literal] : (gethostbynamel($host) ?: []);

        if ($ips === []) {
            throw new ConnectorException("We could not find the server \"{$host}\". Check the address.");
        }

        foreach ($ips as $ip) {
            $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($public === false) {
                throw new ConnectorException('That address points to a private network, which we cannot connect to.');
            }
        }

        return $ips[0];
    }
}
