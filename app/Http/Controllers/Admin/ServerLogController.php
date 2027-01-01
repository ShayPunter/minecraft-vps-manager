<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\PullRunLog;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\ServerRunLog;
use App\Servers\LogPuller;
use App\Servers\RunLog;
use App\Servers\ServerPresenter;
use App\Support\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin → Servers → Log (#5367): a run's log, live while it starts or runs, and kept after
 * the VPS is gone. Admins only (the route group): Minecraft logs player names and IPs.
 */
class ServerLogController extends Controller
{
    private const SHOWN_LINES = 1000;

    private const RUNS_LISTED = 10;

    public function show(Request $request, Server $server): Response
    {
        $runs = $server->runs()->orderByDesc('id')->limit(self::RUNS_LISTED)->get();
        $run = $this->pickRun($request, $server, $runs->first());

        $lines = $run === null ? [] : ServerRunLog::query()
            ->where('server_run_id', $run->id)
            ->orderByDesc('id')
            ->limit(self::SHOWN_LINES)
            ->get(['id', 'source', 'line', 'created_at'])
            ->reverse()
            ->values()
            ->map(fn (ServerRunLog $line): array => self::line($line))
            ->all();

        return Inertia::render('admin/servers/Log', [
            'server' => ['name' => $server->name, 'slug' => $server->slug],
            'runs' => $runs->map(fn (ServerRun $r): array => [
                'id' => $r->id,
                'status' => $r->status->value,
                'status_label' => $r->status->label(),
                'started_at' => $r->created_at?->toIso8601String(),
                'ended_at' => $r->ended_at?->toIso8601String(),
            ])->all(),
            'run' => $run === null ? null : [
                'id' => $run->id,
                'status_label' => self::statusLabel($run),
                'active' => $run->ended_at === null,
                'error' => $run->error,
                'started_at' => $run->created_at?->toIso8601String(),
            ],
            'lines' => $lines,
            // The page opens with the newest ones only; the download has them all.
            'older' => $lines !== [] && ServerRunLog::query()->where('server_run_id', $run->id)->where('id', '<', $lines[0]['id'])->exists(),
            'sourceLabels' => RunLog::LABELS,
            'retentionDays' => RunLog::RETENTION_DAYS,
            // The live view keeps at most this many lines, like the run itself (#5753).
            'maxLines' => RunLog::MAX_LINES,
        ]);
    }

    /**
     * New lines since `after`, for the page's polling.
     */
    public function lines(Request $request, Server $server, RunLog $log, LogPuller $puller): JsonResponse
    {
        $run = $this->pickRun($request, $server, null);
        // A start since the page was opened: it goes on to that run's log (#6574).
        $latest = $server->runs()->max('id');

        if ($run === null) {
            return response()->json(['lines' => [], 'active' => false, 'status_label' => '', 'error' => null, 'latest_run' => $latest]);
        }

        if ($puller->isNeededFor($run)) {
            PullRunLog::dispatch($run->id);
        }

        return response()->json([
            'latest_run' => $latest,
            'lines' => $log->after($run, max(0, $request->integer('after')))
                ->map(fn (ServerRunLog $line): array => self::line($line))->all(),
            'active' => $run->ended_at === null,
            'status_label' => self::statusLabel($run),
            'error' => $run->error,
        ]);
    }

    /**
     * The whole run as a text file (#6757), every line as the page shows it and nothing more.
     */
    public function download(Request $request, Server $server): StreamedResponse
    {
        $run = $this->pickRun($request, $server, null) ?? abort(404);
        SecurityLog::write('server.log-download', ['server' => $server->id, 'run' => $run->id]);

        return response()->streamDownload(function () use ($run): void {
            ServerRunLog::query()
                ->where('server_run_id', $run->id)
                ->select(['id', 'source', 'line'])
                ->lazyById(1000)
                ->each(function (ServerRunLog $line): void {
                    echo '['.RunLog::LABELS[$line->source].'] '.$line->line."\n";
                });
        }, "{$server->slug}-run-{$run->id}.log", ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store, private']);
    }

    private function pickRun(Request $request, Server $server, ?ServerRun $default): ?ServerRun
    {
        if (! $request->filled('run')) {
            return $default;
        }

        $run = $server->runs()->whereKey($request->integer('run'))->first();

        return $run ?? abort(404);
    }

    private static function statusLabel(ServerRun $run): string
    {
        return ServerPresenter::healthLabel(ServerPresenter::healthOf($run)) ?? $run->status->label();
    }

    /**
     * @return array{id: int, source: string, line: string, at: string|null}
     */
    private static function line(ServerRunLog $line): array
    {
        return ['id' => $line->id, 'source' => $line->source, 'line' => $line->line, 'at' => $line->created_at?->toIso8601String()];
    }
}
