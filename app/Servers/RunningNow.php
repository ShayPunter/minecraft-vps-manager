<?php

namespace App\Servers;

use App\Enums\Visibility;
use App\Models\ServerRun;

/**
 * Admin → Servers (#6744): how many servers run now, what they cost an hour, and who started
 * each one and when. Admins only: the pages everyone sees use ServerPresenter.
 */
class RunningNow
{
    public function __construct(private readonly ServerCatalog $catalog) {}

    /**
     * hourly is the sum of the prices that are known (null: none is), unpriced how many VPSes it
     * leaves out. A run whose VPS isn't made yet costs nothing.
     *
     * @return array{count: int, hourly: float|null, unpriced: int, runs: array<int, array{since: string|null, by: string|null}>}
     */
    public function props(): array
    {
        $active = ServerRun::query()->active()->with(['starter:id,name', 'server:id,location,visibility'])->get();
        $prices = [];
        $unpriced = 0;
        $runs = [];

        foreach ($active as $run) {
            $runs[$run->server_id] = [
                'since' => $run->created_at?->toIso8601String(),
                'by' => $this->startedBy($run),
            ];

            if ($run->provider_server_id === null) {
                continue;
            }

            // Runs from before #6744 don't know their type, so their price stays unknown.
            $price = $run->server_type === null ? null : $this->catalog->hourlyPrice($run->server_type, $run->location ?? $run->server->location);

            if ($price === null) {
                $unpriced++;
            } else {
                $prices[] = $price;
            }
        }

        return [
            'count' => $active->count(),
            'hourly' => $prices === [] ? null : array_sum($prices),
            'unpriced' => $unpriced,
            'runs' => $runs,
        ];
    }

    /** "Pat", "a guest" or "joining"; null for an account that's been deleted since. */
    private function startedBy(ServerRun $run): ?string
    {
        return match (true) {
            $run->started_by_join => 'joining',
            $run->starter !== null => $run->starter->name,
            // Guests can't start a private server.
            $run->server->visibility !== Visibility::Private => 'a guest',
            default => null,
        };
    }
}
