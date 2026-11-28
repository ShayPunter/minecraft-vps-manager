<?php

namespace App\WorldStorage\Links;

use Closure;

/**
 * What CountingFilter has seen of a link import's download (#6094).
 */
final class LinkProgress
{
    public int $bytes = 0;

    public string $head = '';

    public ?string $error = null;

    private float $reportedAt = 0;

    /**
     * @param  Closure(int): void  $report  called with the bytes so far, at most every few seconds
     */
    public function __construct(
        public readonly int $maxBytes,
        private readonly Closure $report,
        private readonly float $everySeconds = 3.0,
    ) {}

    public function tick(): void
    {
        $now = microtime(true);

        if ($now - $this->reportedAt >= $this->everySeconds) {
            $this->reportedAt = $now;
            ($this->report)($this->bytes);
        }
    }
}
