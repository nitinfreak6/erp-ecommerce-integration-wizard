<?php

namespace App\Connectors\Odoo;

use App\Connectors\ConnectorException;
use App\Connectors\Support\SafeUrl;
use PhpXmlRpc\Client;
use PhpXmlRpc\Encoder;
use PhpXmlRpc\Request;
use PhpXmlRpc\Response;
use PhpXmlRpc\Value;

/**
 * Minimal Odoo XML-RPC client (ported from the reference connector).
 *
 * Differences from the reference: credentials come from the constructor
 * (one visitor per instance, no global settings or shared cache), the URL is
 * checked by SafeUrl, and retries are short because a visitor is waiting.
 */
class OdooClient
{
    private Encoder $encoder;
    private string $url;
    private ?string $pinnedIp;
    private string $host;
    private int $port;
    private ?int $uid = null;

    /** @var list<int> */
    private array $retryDelays;
    private int $timeout;

    public function __construct(
        string $url,
        private readonly string $db,
        private readonly string $username,
        private readonly string $apiKey,
    ) {
        $resolved = SafeUrl::resolve($this->normalizeUrl($url));
        $this->url = $resolved['url'];
        $this->host = $resolved['host'];
        $this->port = $resolved['port'];
        $this->pinnedIp = $resolved['ip'];

        $this->encoder = new Encoder();
        $this->timeout = (int) config('connectors.odoo.timeout', 30);
        $this->retryDelays = config('connectors.odoo.retry_delays', [1, 3]);
    }

    /** Users paste browser URLs; reduce them to the Odoo root. */
    private function normalizeUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');
        $url = preg_replace('#/(web|odoo)(/.*)?$#', '', $url) ?? $url;

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (str_starts_with($url, 'http://') && (str_ends_with($host, '.odoo.com') || str_ends_with($host, '.odoo.sh'))) {
            $url = 'https://'.substr($url, 7);
        }

        return $url;
    }

    public function baseUrl(): string
    {
        return $this->url;
    }

    // ── Authentication ───────────────────────────────────────────────────

    public function authenticate(): int
    {
        $response = $this->send('/xmlrpc/2/common', new Request('authenticate', [
            new Value($this->db, 'string'),
            new Value($this->username, 'string'),
            new Value($this->apiKey, 'string'),
            new Value([], 'struct'),
        ]));

        if ($response->faultCode()) {
            throw new ConnectorException($this->friendlyFault($response->faultString(), true));
        }

        $uid = $response->value()->scalarval();

        // Odoo returns false for wrong db / user / key.
        if (! is_numeric($uid) || (int) $uid <= 0) {
            throw new ConnectorException(
                'Odoo rejected the login. Check the database name, username and API key.'
            );
        }

        return $this->uid = (int) $uid;
    }

    /** The signed-in user's id. */
    public function uid(): int
    {
        return $this->uid ?? $this->authenticate();
    }

    /** @return array<string,mixed> */
    public function version(): array
    {
        $response = $this->send('/xmlrpc/2/common', new Request('version', []));

        if ($response->faultCode()) {
            throw new ConnectorException($this->friendlyFault($response->faultString(), true));
        }

        return (array) $this->encoder->decode($response->value());
    }

    // ── Execute ──────────────────────────────────────────────────────────

    public function executeKw(string $model, string $method, array $args = [], array $kwargs = []): mixed
    {
        $uid = $this->uid ?? $this->authenticate();

        $response = $this->send('/xmlrpc/2/object', new Request('execute_kw', [
            new Value($this->db, 'string'),
            new Value($uid, 'int'),
            new Value($this->apiKey, 'string'),
            new Value($model, 'string'),
            new Value($method, 'string'),
            $this->encoder->encode($args),
            $this->encoder->encode((object) $kwargs),
        ]));

        if ($response->faultCode()) {
            throw new ConnectorException($this->friendlyFault($response->faultString(), false, "{$model}.{$method}"));
        }

        return $this->encoder->decode($response->value());
    }

    public function searchCount(string $model, array $domain = []): int
    {
        return (int) $this->executeKw($model, 'search_count', [$domain]);
    }

    /** @return list<array<string,mixed>> */
    public function searchRead(string $model, array $domain, array $fields, array $options = []): array
    {
        return $this->executeKw($model, 'search_read', [$domain], array_merge(['fields' => $fields], $options));
    }

    public function create(string $model, array $values): int
    {
        return (int) $this->executeKw($model, 'create', [$values]);
    }

    // ── Transport ────────────────────────────────────────────────────────

    /** One XML-RPC call, retrying only on HTTP 429 / rate-limit responses. */
    private function send(string $endpoint, Request $request): Response
    {
        $client = new Client($this->url.$endpoint);
        $client->setSSLVerifyPeer(true);

        $curl = [
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_FOLLOWLOCATION => false, // a redirect could point at an internal host
        ];
        if ($this->pinnedIp !== null) {
            $curl[CURLOPT_RESOLVE] = ["{$this->host}:{$this->port}:{$this->pinnedIp}"];
        }
        $client->setCurlOptions($curl);

        $attempts = count($this->retryDelays) + 1;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $response = $client->send($request);

            if (! $response->faultCode() || ! $this->isRateLimit($response->faultString()) || $attempt === $attempts) {
                return $response;
            }

            sleep($this->retryDelays[$attempt - 1]);
        }

        return $response;
    }

    private function isRateLimit(string $text): bool
    {
        $t = strtolower($text);

        return str_contains($t, '429') || str_contains($t, 'too many requests') || str_contains($t, 'rate limit');
    }

    /**
     * Turn a raw fault into something safe and helpful. Raw faults can carry
     * Python tracebacks, so they are only logged, never returned.
     */
    private function friendlyFault(string $fault, bool $isConnect, string $where = ''): string
    {
        $lower = strtolower($fault);

        if (str_contains($fault, '303') || str_contains($fault, '302') || str_contains($fault, '301') || str_contains($lower, 'redirect')) {
            return 'The server redirected instead of answering. Use the Odoo base address only, e.g. https://yourcompany.odoo.com (https, no /web).';
        }
        if (str_contains($lower, 'could not resolve') || str_contains($lower, 'connection refused') || str_contains($lower, 'timed out') || str_contains($lower, 'ssl')) {
            return 'We could not reach that Odoo server. Check the address and that it is online with a valid HTTPS certificate.';
        }
        if (str_contains($fault, '404')) {
            return 'That address does not look like an Odoo server (XML-RPC was not found).';
        }
        if (str_contains($lower, 'accesserror') || str_contains($lower, 'access denied') || str_contains($lower, 'not allowed')) {
            return 'This Odoo user does not have permission to read that data. Use a user with access to Sales and Inventory.';
        }
        if ($this->isRateLimit($fault)) {
            return 'Odoo is rate limiting requests. Please wait a minute and try again.';
        }

        logger()->warning('Odoo fault', ['where' => $where, 'fault' => mb_substr($fault, 0, 1000)]);

        return $isConnect
            ? 'We could not log in to Odoo. Check the address, database name, username and API key.'
            : 'Odoo returned an error'.($where !== '' ? " ({$where})" : '').'.';
    }
}
