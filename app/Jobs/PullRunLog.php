<?php

namespace App\Jobs;

use App\Models\ServerRun;
use App\Servers\LogPuller;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads a run's log over SSH for an open log page (#6574), when the VPS's own shipper isn't heard
 * from. Unique per run: however many pages poll, one reads at a time. servers:watch does the same
 * every minute without a page open.
 */
class PullRunLog implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 60;

    public int $timeout = 60;

    public function __construct(public readonly int $runId) {}

    public function uniqueId(): string
    {
        return (string) $this->runId;
    }

    public function handle(LogPuller $puller): void
    {
        $run = ServerRun::query()->find($this->runId);

        if ($run !== null && $puller->isNeededFor($run)) {
            $puller->pull($run);
        }
    }
}
