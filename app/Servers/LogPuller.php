<?php

namespace App\Servers;

use App\Enums\RunStatus;
use App\Models\ServerRun;
use App\Models\ServerRunLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The second way a run's log gets here (#6574). The VPS posts it (RunLog's shipper), but a
 * firewall or a wrong address can keep every post out, and then a boot showed nothing at all. When
 * the shipper isn't heard from, the app reads Minecraft's journal over SSH, which it needs anyway to
 * start and stop the server, and says in the log why.
 *
 * Once it has taken over it keeps going for that run, and the shipper's journal lines are dropped,
 * so none is there twice.
 */
class LogPuller
{
    /** In every command it runs, so the fake shell knows it. */
    public const MARK = 'mvm-log-pull';

    private const KEEP_SECONDS = 86400;

    public function __construct(
        private readonly RemoteShell $shell,
        private readonly RunLog $log,
    ) {}

    public static function hasTakenOver(ServerRun $run): bool
    {
        return Cache::has(self::key($run));
    }

    public function isNeededFor(ServerRun $run): bool
    {
        return $run->ended_at === null
            && $run->ipv4 !== null
            // The world is in and Minecraft was started: before that there's no journal.
            && $run->prepared_at !== null
            && in_array($run->status, [RunStatus::Starting, RunStatus::Online], true)
            && (self::hasTakenOver($run) || $this->log->isSilent($run));
    }

    /** Every minute, from servers:watch. */
    public function pullSilent(): void
    {
        ServerRun::query()->active()->whereNotNull('prepared_at')->with('server')->get()
            ->filter(fn (ServerRun $run): bool => $this->isNeededFor($run))
            ->each(fn (ServerRun $run) => $this->pull($run));
    }

    public function pull(ServerRun $run): void
    {
        $lock = Cache::lock("mvm:log-pull:{$run->id}:lock", 60);

        if (! $lock->get()) {
            return;
        }

        try {
            $cursor = Cache::get(self::key($run));
            $result = $this->shell->run((string) $run->ipv4, self::command($run, is_string($cursor) ? $cursor : ''), 20, $run->ssh_private_key, $run->ssh_host_key);

            if (preg_match('/^'.self::MARK.' answer=(\d*)$/m', $result->output, $m) !== 1) {
                return;
            }

            if (! is_string($cursor)) {
                $this->log->note($run, 'The VPS couldn\'t send its log to the app ('.self::why($m[1]).'), so the app reads it over SSH.');
                Log::warning("Run {$run->id}: the log shipper isn't heard from (last answer: {$m[1]}), reading its log over SSH.");
            }

            $next = preg_match_all('/^-- cursor: ([A-Za-z0-9=;]+)$/m', $result->output, $cursors) > 0 ? (string) end($cursors[1]) : null;
            $this->log->append($run, 'minecraft', (string) preg_replace('/^(?:'.self::MARK.' answer=|-- cursor: ).*\R?/m', '', $result->output));
            Cache::put(self::key($run), $next ?? (is_string($cursor) ? $cursor : ''), self::KEEP_SECONDS);
        } catch (RemoteShellException $e) {
            Log::info("Run {$run->id}: couldn't read its log over SSH: {$e->getMessage()}");
        } finally {
            $lock->release();
        }
    }

    /**
     * The next journal entries after the cursor. Without one: after the last line the shipper did
     * send, or from the start.
     */
    private static function command(ServerRun $run, string $cursor): string
    {
        $from = '';

        if (preg_match('/^[A-Za-z0-9=;]+$/D', $cursor) === 1) {
            $from = " --after-cursor '{$cursor}' -n 2000";
        } else {
            $last = ServerRunLog::query()->where('server_run_id', $run->id)->where('source', 'minecraft')->orderByDesc('id')->first();
            $from = ($last?->created_at !== null ? " --since '@{$last->created_at->getTimestamp()}'" : '').' -n +2000';
        }

        return 'echo "'.self::MARK.' answer=$(cat '.RunLog::DIR.'/last-code 2>/dev/null)"; '
            .'journalctl -q -u '.CloudInit::unitName($run->server).' -o short-iso --no-pager --show-cursor'.$from
            .' 2>/dev/null | cut -b 1-'.RunLog::MAX_LINE_LENGTH;
    }

    private static function why(string $code): string
    {
        return match ($code) {
            '' => 'its log sender isn\'t running',
            '000' => 'it couldn\'t connect',
            '403' => 'its posts were refused with HTTP 403, probably by Cloudflare or another firewall',
            default => "the last answer was HTTP {$code}",
        };
    }

    private static function key(ServerRun $run): string
    {
        return "mvm:log-pull:{$run->id}";
    }
}
