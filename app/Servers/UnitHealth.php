<?php

namespace App\Servers;

/**
 * What CloudInit::healthCommand() printed: the VPS's clock, systemd's view of the Minecraft
 * unit, and whether anything listens on Minecraft's port (CrashGuard).
 */
final readonly class UnitHealth
{
    public function __construct(
        public int $now,
        public string $activeState,
        public string $subState,
        public string $result,
        public string $exitStatus,
        public ?int $activeSince,
        public bool $listening,
    ) {}

    /**
     * Null when the output isn't what the command prints (the VPS answered something else).
     */
    public static function parse(string $output): ?self
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), fn (string $line): bool => $line !== ''));

        if ($lines === [] || preg_match('/^\d+$/', $lines[0]) !== 1) {
            return null;
        }

        $now = (int) array_shift($lines);
        $last = end($lines);
        $listening = is_string($last) && preg_match('/^\d+$/', $last) === 1 && (int) $last > 0;
        $props = [];

        foreach ($lines as $line) {
            if (preg_match('/^([A-Za-z]+)=(.*)$/', $line, $m) === 1) {
                $props[$m[1]] = $m[2];
            }
        }

        if (! isset($props['ActiveState'])) {
            return null;
        }

        $since = preg_match('/^@(\d+)$/', $props['ActiveEnterTimestamp'] ?? '', $m) === 1 ? (int) $m[1] : null;

        return new self(
            now: $now,
            activeState: $props['ActiveState'],
            subState: $props['SubState'] ?? '',
            result: $props['Result'] ?? '',
            exitStatus: $props['ExecMainStatus'] ?? '',
            activeSince: $since !== null && $since > 0 ? $since : null,
            listening: $listening,
        );
    }

    public function isRunning(): bool
    {
        return $this->activeState === 'active';
    }

    /** systemd is bringing it back on its own (between restarts, or starting it). */
    public function isComingBack(): bool
    {
        return in_array($this->activeState, ['activating', 'reloading'], true);
    }

    /** Seconds since systemd last (re)started it, null when it doesn't say. */
    public function uptimeSeconds(): ?int
    {
        return $this->activeSince === null ? null : max(0, $this->now - $this->activeSince);
    }
}
