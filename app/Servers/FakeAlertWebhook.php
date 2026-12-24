<?php

namespace App\Servers;

use App\WorldStorage\Links\PinnedHttpsFetcher;

/**
 * E2E (#6545): nothing is posted. A name with "private" in it points at a private address, and a
 * path with "gone" in it answers 404 like a deleted Discord webhook.
 */
class FakeAlertWebhook extends AlertWebhook
{
    public function __construct()
    {
        parent::__construct(new PinnedHttpsFetcher(fn (string $host): array => [str_contains($host, 'private') ? '10.0.0.5' : '1.1.1.1']));
    }

    protected function post(string $url, array $body, ?array $pin): int
    {
        return str_contains($url, 'gone') ? 404 : 204;
    }
}
