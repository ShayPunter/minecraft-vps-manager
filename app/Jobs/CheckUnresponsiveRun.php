<?php

namespace App\Jobs;

use App\Models\ServerRun;
use App\Servers\CrashGuard;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * An online run stopped answering (CrashGuard): ask systemd over SSH and start or restart
 * Minecraft. Queued, since a restart of a hung server waits up to TimeoutStopSec (300 s) for
 * it to save. One try; the watchdog queues it again a minute later while it's still down.
 */
class CheckUnresponsiveRun implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // The restart (TimeoutStopSec 300 + start) plus the health check.
    public int $timeout = 480;

    public int $uniqueFor = 600;

    public function __construct(public readonly int $runId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->runId;
    }

    public function handle(CrashGuard $guard): void
    {
        $run = ServerRun::query()->find($this->runId);

        if ($run !== null) {
            $guard->check($run);
        }
    }
}
