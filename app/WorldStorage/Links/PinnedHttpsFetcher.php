<?php

namespace App\WorldStorage\Links;

use Closure;

/**
 * Downloads a link import (#6094) over HTTPS with PHP's own stream wrapper, so the body can
 * be read as it arrives and streamed into world storage (Guzzle's curl handler would buffer
 * it all to a temp file first).
 *
 * The host is resolved once and every address it gives must be public (no loopback,
 * private, link-local or reserved ranges); the connection then goes to that address while
 * TLS still checks the certificate for the host name, so DNS can't be switched to an
 * internal address between the check and the request. Redirects are followed by hand, at
 * most five, and every hop is checked the same way.
 *
 * `$allowPlainLoopback` is for tests only: http:// and 127.0.0.1 are allowed, so a
 * `php -S` server can stand in for a download host.
 */
class PinnedHttpsFetcher implements LinkFetcher
{
    private const MAX_REDIRECTS = 5;

    /** @var Closure(string): list<string> */
    private readonly Closure $resolve;

    /**
     * @param  (Closure(string): list<string>)|null  $resolve  host => IPv4/IPv6 addresses
     */
    public function __construct(
        ?Closure $resolve = null,
        private readonly int $timeoutSeconds = 60,
        private readonly bool $allowPlainLoopback = false,
        private readonly string $purpose = 'world import',
    ) {
        $this->resolve = $resolve ?? self::systemResolver(...);
    }

    public static function isPublicAddress(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    public function open(string $url): LinkDownload
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$scheme, $host, $port, $target] = $this->pin($url);

            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => "Host: {$host}".($port !== null ? ":{$port}" : '')."\r\n"
                        ."User-Agent: MinecraftVPSManager ({$this->purpose})\r\n"
                        ."Accept: */*\r\n",
                    'follow_location' => 0,
                    'ignore_errors' => true,
                    'timeout' => $this->timeoutSeconds,
                    'protocol_version' => 1.1,
                ],
                'ssl' => [
                    'peer_name' => $host,
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'SNI_enabled' => true,
                ],
            ]);

            // PHP reports a TLS failure as several warnings, the useful one first.
            $warnings = [];
            set_error_handler(function (int $level, string $message) use (&$warnings): bool {
                $warnings[] = $message;

                return true;
            });

            try {
                $stream = fopen($target, 'rb', false, $context);
            } finally {
                restore_error_handler();
            }

            if ($stream === false) {
                $all = implode(' ', $warnings);
                $why = match (true) {
                    str_contains($all, 'certificate verify failed') => "its certificate isn't valid",
                    str_contains($all, 'timed out') => 'it timed out',
                    str_contains($all, 'Connection refused') => 'the connection was refused',
                    default => preg_replace('/^fopen\([^)]*\): /', '', $warnings[0] ?? 'no answer'),
                };

                throw new LinkRefused("Couldn't download from {$host}: {$why}.");
            }

            /** @var list<string> $headers */
            $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
            $status = $this->status($headers);
            $location = $this->header($headers, 'location');

            if ($status >= 300 && $status < 400 && $location !== null) {
                fclose($stream);
                $url = $this->follow($scheme, $host, $port, $url, $location);

                continue;
            }

            if ($status !== 200) {
                fclose($stream);

                throw new LinkRefused("The link answered HTTP {$status}".($status === 403 ? ' (it may have expired)' : '').'.');
            }

            $length = $this->header($headers, 'content-length');

            return new LinkDownload($stream, $length !== null && ctype_digit($length) ? (int) $length : null);
        }

        throw new LinkRefused('The link redirected more than '.self::MAX_REDIRECTS.' times.');
    }

    /**
     * The same check for a request made elsewhere (alert webhooks, #6545): where it may connect.
     *
     * @return array{host: string, port: int, address: string}
     *
     * @throws LinkRefused
     */
    public function target(string $url): array
    {
        [$scheme, $host, $port, , $address] = $this->pin($url);

        return ['host' => $host, 'port' => $port ?? ($scheme === 'https' ? 443 : 80), 'address' => $address];
    }

    /**
     * Check the URL and resolve its host to the one address the request will go to.
     *
     * @return array{0: string, 1: string, 2: int|null, 3: string, 4: string} scheme, host, port, the URL with the address in place of the host, that address
     */
    private function pin(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($parts === false || $host === '' || ! ($scheme === 'https' || ($scheme === 'http' && $this->allowPlainLoopback))) {
            throw new LinkRefused('Give a full https:// link.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new LinkRefused('Links with a user name or password in them aren\'t allowed.');
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolve)($host);

        if ($addresses === []) {
            throw new LinkRefused("Couldn't find {$host}.");
        }

        foreach ($addresses as $address) {
            $loopback = $this->allowPlainLoopback && in_array($address, ['127.0.0.1', '::1'], true);

            if (! $loopback && ! self::isPublicAddress($address)) {
                throw new LinkRefused("{$host} points at a private or local address, which isn't allowed.");
            }
        }

        $address = $addresses[0];
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $target = $scheme.'://'.(str_contains($address, ':') ? "[{$address}]" : $address)
            .($port !== null ? ":{$port}" : '')
            .($parts['path'] ?? '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');

        return [$scheme, $host, $port, $target, $address];
    }

    /**
     * @param  list<string>  $headers
     */
    private function status(array $headers): int
    {
        // With redirects off, the wrapper keeps only this response's lines.
        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return $status ?? 0;
    }

    /**
     * @param  list<string>  $headers
     */
    private function header(array $headers, string $name): ?string
    {
        $value = null;

        foreach ($headers as $line) {
            if (stripos($line, $name.':') === 0) {
                $value = trim(substr($line, strlen($name) + 1));
            }
        }

        return $value;
    }

    private function follow(string $scheme, string $host, ?int $port, string $url, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            return $location;
        }

        $origin = $scheme.'://'.$host.($port !== null ? ":{$port}" : '');

        if (str_starts_with($location, '//')) {
            return $scheme.':'.$location;
        }

        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');
        [$relative, $query] = array_pad(explode('?', $location, 2), 2, null);
        $merged = substr($path, 0, (int) strrpos($path, '/') + 1).$relative;

        return $origin.self::removeDotSegments($merged).($query !== null ? '?'.$query : '');
    }

    /** RFC 3986 5.2.4, for a relative Location like "../world.zip". */
    private static function removeDotSegments(string $path): string
    {
        $out = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                if (count($out) > 1) {
                    array_pop($out);
                }
            } elseif ($segment !== '.') {
                $out[] = $segment;
            }
        }

        $joined = implode('/', $out);

        return str_starts_with($joined, '/') ? $joined : '/'.$joined;
    }

    /**
     * @return list<string>
     */
    private static function systemResolver(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];

        foreach (is_array($records) ? $records : [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($ip)) {
                $addresses[] = $ip;
            }
        }

        // IPv4 first: some hosts' IPv6 isn't reachable from every server.
        usort($addresses, fn (string $a, string $b): int => (int) str_contains($a, ':') <=> (int) str_contains($b, ':'));

        return $addresses;
    }
}
