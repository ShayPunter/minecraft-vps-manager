<?php

namespace App\Jobs;

use App\Enums\RunStatus;
use App\Models\ServerRun;
use App\Servers\ServerLauncher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Saves the world and deletes the VPS for a run that ServerLauncher::requestStop() marked
 * "stopping". One try; a big modpack can take minutes to save, hence the long timeout
 * (the database queue's retry_after is above it).
 */
class StopServerRun implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // Above the SSH stop (360 s) plus the longest save.sh (minecraft.max_save_minutes, 3 h,
    // Server::saveTimeoutSeconds()), below the stuck-stop check at the cap (3 h 15 min) and
    // the queue's retry_after (14700). A job's own timeout wins over the worker's --timeout.
    public int $timeout = 11400;

    public function __construct(
        public readonly int $runId,
        public readonly bool $force = false,
    ) {
        $this->afterCommit();
    }

    public function handle(ServerLauncher $launcher): void
    {
        $run = ServerRun::query()->find($this->runId);

        if ($run !== null) {
            $launcher->stop($run, $this->force);
        }
    }

    public function failed(?Throwable $e): void
    {
        $run = ServerRun::query()->find($this->runId);

        if ($run !== null && $run->status === RunStatus::Stopping) {
            app(ServerLauncher::class)->stopFailed($run, 'The stop job crashed: '.($e?->getMessage() ?? 'unknown error'));
        }
    }
}
