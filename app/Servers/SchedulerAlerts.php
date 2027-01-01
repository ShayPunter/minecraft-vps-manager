<?php

namespace App\Servers;

use App\Support\Heartbeat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Says so when the watchdog itself is in trouble (#7215): without it, servers nobody plays on
 * keep running and costing money. Each alert at most once an hour.
 *
 * It can't see the whole scheduler stopping, because then nothing here runs either.
 */
class SchedulerAlerts
{
    /** servers:watch runs every minute, and its lock lasts this long after a pass that died. */
    private const WATCH_MINUTES = 10;

    /** The sweep queues a heartbeat job every 10 minutes. */
    private const QUEUE_MINUTES = 30;

    public function __construct(private readonly Alerter $alerter) {}

    /** A scheduled command exited with an error. */
    public function failed(string $command): void
    {
        $this->once(
            "failed:{$command}",
            "{$command} went wrong",
            "Part of it didn't finish, so a server may not stop by itself. The app's log says what happened. Check Admin → Servers for servers that should be off.",
        );
    }

    /** From servers:sweep: are servers:watch and the queue worker still at work? */
    public function checkBeats(): void
    {
        $watch = Heartbeat::last(Heartbeat::SCHEDULER);

        if ($watch !== null && $watch->lessThan(now()->subMinutes(self::WATCH_MINUTES))) {
            $this->once(
                'watch',
                "The watchdog isn't running",
                "servers:watch last finished {$watch->diffForHumans()} and should every minute. Until it does, idle servers keep running. Check Admin → Servers, and the scheduler with php artisan app:doctor.",
            );
        }

        $queue = Heartbeat::last(Heartbeat::QUEUE);

        // The sync queue has no worker. A busy worker gets to the heartbeat after its job.
        if (config('queue.default') !== 'sync' && $queue !== null && $queue->lessThan(now()->subMinutes(self::QUEUE_MINUTES)) && ! $this->workerIsBusy()) {
            $this->once(
                'queue',
                "The queue worker isn't running",
                "It last ran a job {$queue->diffForHumans()}. Until it's back, servers can't start, and a stop doesn't save the world or delete the VPS. Check it with php artisan app:doctor.",
            );
        }
    }

    /** A job is being worked on, and isn't past the time after which the queue gives it up. */
    private function workerIsBusy(): bool
    {
        $connection = (array) config('queue.connections.'.config('queue.default'));

        if (($connection['driver'] ?? null) !== 'database') {
            return false;
        }

        return DB::connection($connection['connection'] ?? null)->table((string) $connection['table'])
            ->where('reserved_at', '>', now()->subSeconds((int) $connection['retry_after'])->getTimestamp())
            ->exists();
    }

    private function once(string $key, string $subject, string $message): void
    {
        if (Cache::add("mvm:scheduler-alert:{$key}", 1, 3600)) {
            $this->alerter->send($subject, $message);
        }
    }
}
