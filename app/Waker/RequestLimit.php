<?php

namespace App\Waker;

/**
 * How many requests one address may have answered per minute (#7200): each answer costs
 * database queries. Kept in memory, since one process answers them all.
 */
final class RequestLimit
{
    private float $since = 0.0;

    /** @var array<string, int> */
    private array $used = [];

    public function __construct(private readonly int $perMinute = 60) {}

    public function allow(string $ip): bool
    {
        $now = microtime(true);

        if ($now - $this->since >= 60) {
            $this->since = $now;
            $this->used = [];
        }

        $this->used[$ip] = ($this->used[$ip] ?? 0) + 1;

        return $this->used[$ip] <= $this->perMinute;
    }
}
