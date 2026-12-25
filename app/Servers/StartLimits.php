<?php

namespace App\Servers;

use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\WorldStorage\StorageUnavailable;
use App\WorldStorage\WorldStorage;
use Illuminate\Support\Collection;

/**
 * Why Start can't work right now, for the cards (#6742): the same limits, in the same order, as
 * ServerLauncher::start() and GuestStarts::check(), which still decide when someone presses it.
 * One per page: every number is read once, and only if a server on it could be started, since
 * open pages ask for it with every poll.
 */
class StartLimits
{
    private ?bool $storageReady = null;

    private ?int $active = null;

    /** @var array<int, int>|null */
    private ?array $guestStarts = null;

    /**
     * @param  Collection<int, Server>  $servers
     */
    public function __construct(private readonly Collection $servers, private readonly ?User $viewer) {}

    /**
     * @return array{reason: string, login: bool}|null login: logging in lifts it
     */
    public function blocking(Server $server): ?array
    {
        if (! $this->storageReady()) {
            return ['reason' => StartRefused::noWorldStorage($this->viewer)->getMessage(), 'login' => false];
        }

        if ($server->needsEula()) {
            return ['reason' => StartRefused::eulaNotAccepted($server->name, $this->viewer)->getMessage(), 'login' => false];
        }

        $cap = (int) config('minecraft.max_running');
        $this->active ??= ServerRun::query()->active()->count();

        if ($this->active >= $cap) {
            return [
                'reason' => ($cap === 1 ? 'The only server slot is in use.' : "All {$cap} server slots are in use.")
                    .' You can start it when another server has stopped.',
                'login' => false,
            ];
        }

        if ($this->viewer !== null) {
            return null;
        }

        $perDay = GuestStarts::perDay();
        $this->guestStarts ??= GuestStarts::usedTodayBy($this->servers->map(fn (Server $server): int => $server->id)->all());

        return match (true) {
            $perDay === 0 => ['reason' => "Guests can't start servers.", 'login' => true],
            ($this->guestStarts[$server->id] ?? 0) >= $perDay => [
                'reason' => 'Guests have started it '.($perDay === 1 ? 'once' : "{$perDay} times").' today, the most allowed.',
                'login' => true,
            ],
            $this->active >= $cap - GuestStarts::freeSlots() => [
                'reason' => 'The last free server slot is kept for people who are logged in.',
                'login' => true,
            ],
            default => null,
        };
    }

    private function storageReady(): bool
    {
        if ($this->storageReady === null) {
            try {
                app(WorldStorage::class)->settings();
                $this->storageReady = true;
            } catch (StorageUnavailable) {
                $this->storageReady = false;
            }
        }

        return $this->storageReady;
    }
}
