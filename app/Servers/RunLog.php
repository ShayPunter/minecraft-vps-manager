<?php

namespace App\Servers;

use App\Models\Server;
use App\Models\ServerRun;
use App\Models\ServerRunLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A run's log (#5367): what the VPS did and what Minecraft printed, kept after the VPS is
 * deleted so a start that never came online can be understood.
 *
 *   - The log shipper on the VPS (a root systemd unit, the first thing prepare.sh starts) posts
 *     every 2 seconds what's new in the setup output, prepare.sh's output and Minecraft's journal
 *     to POST /runs/{id}/log, with a token that only appends to that run's log (#6574).
 *   - What the shipper didn't get to of prepare.sh's output is added by the app (finishPrepare()).
 *   - When the shipper isn't heard from, the app reads the journal over SSH itself (LogPuller).
 *   - Before a VPS that never came online is deleted, the app pulls the last journal lines
 *     over SSH (source "fallback"), in case the shipper never got going.
 *
 * Each run keeps its newest MAX_LINES lines; everything goes after RETENTION_DAYS.
 */
class RunLog
{
    /** What the log page and its download call each source. */
    public const LABELS = ['setup' => 'setup', 'prepare' => 'prepare', 'minecraft' => 'server', 'fallback' => 'pulled', 'watchdog' => 'app'];

    public const MAX_LINES = 5000;

    public const MAX_LINE_LENGTH = 2000;

    public const MAX_BATCH_BYTES = 512 * 1024;

    public const MAX_BATCH_LINES = 2000;

    /**
     * Journal entries the shipper sends per POST, each cut to MAX_LINE_LENGTH bytes on the
     * VPS, so a batch always fits under MAX_BATCH_BYTES (Shay, Nov 29: ATM10 To the Sky's
     * boot made 659 KB batches; every one got a 413 and the shipper retried it forever).
     */
    public const SHIP_BATCH_ENTRIES = 250;

    public const RETENTION_DAYS = 14;

    /** Nothing from the shipper for this long (it says something every 10 s) and LogPuller steps in. */
    public const SILENT_SECONDS = 30;

    public const DIR = '/root/.mvm-log';

    public const SHIPPER_UNIT = 'mvm-log-ship.service';

    /**
     * How a line that systemd itself wrote starts in `journalctl -o short-iso`: time, host,
     * "systemd[1]: ". What Minecraft prints, player chat included, has its own process name
     * there, so a pattern that starts with this can't be typed in the game (#7178).
     */
    private const SYSTEMD = '^\S+ \S+ systemd\[1\]: ';

    private const DONE = '/\bDone \([0-9.,]+s\)!/';

    /**
     * What the Java runtime prints itself (a plugin that needs a newer Java, no memory left),
     * straight after the journal's process name. The server's own logger puts a time or a
     * bracket there, so nothing a player types starts a line like this.
     */
    private const FROM_JAVA = '/^\S+ \S+ [^\s\[]+\[\d+\]: (?:(?:Caused by: |Exception in thread "[^"]*" )?java\.lang\.(?:UnsupportedClassVersionError|OutOfMemoryError)\b|# |OpenJDK |Java HotSpot)/';

    /**
     * A new token for the run's shipper: only its hash is stored, the token goes to the VPS.
     */
    public function issueToken(ServerRun $run): string
    {
        $token = Str::random(48);
        $run->log_token_hash = hash('sha256', $token);
        $run->save();
        $this->heardFrom($run);

        return $token;
    }

    /**
     * The shipper posted something, a heartbeat included. A new token counts too: it gets
     * SILENT_SECONDS to start.
     */
    public function heardFrom(ServerRun $run): void
    {
        Cache::put("mvm:log-seen:{$run->id}", true, self::SILENT_SECONDS);
    }

    public function isSilent(ServerRun $run): bool
    {
        return ! Cache::has("mvm:log-seen:{$run->id}");
    }

    /** One line from the app itself ("app" on the log page). */
    public function note(ServerRun $run, string $line): void
    {
        $this->append($run, 'watchdog', $line);
    }

    /**
     * prepare.sh has ended. The shipper sent its lines while it ran, in order: the app only adds
     * the rest. After a failure the VPS is about to go, so its token stops working first and a
     * late batch can't repeat them; after a success the shipper sends the last ones itself.
     */
    public function finishPrepare(ServerRun $run, CarbonInterface $since, string $output, bool $succeeded): void
    {
        $sent = ServerRunLog::query()->where('server_run_id', $run->id)->where('source', 'prepare')->where('created_at', '>=', $since)->count();

        if ($succeeded && $sent > 0) {
            return;
        }

        if ($sent > 0) {
            $run->log_token_hash = null;
            $run->save();
            // Counted again now nothing can be added.
            $sent = ServerRunLog::query()->where('server_run_id', $run->id)->where('source', 'prepare')->where('created_at', '>=', $since)->count();
        }

        $this->append($run, 'prepare', implode("\n", array_slice(self::lines($output), $sent)));
    }

    /**
     * @return list<string>
     */
    private static function lines(string $text): array
    {
        return array_values(array_filter(
            array_map(fn (string $line): string => rtrim($line, "\r"), preg_split('/\n/', $text) ?: []),
            fn (string $line): bool => trim($line) !== '',
        ));
    }

    public function tokenMatches(ServerRun $run, string $token): bool
    {
        return $run->log_token_hash !== null && $token !== '' && hash_equals($run->log_token_hash, hash('sha256', $token));
    }

    /**
     * Add lines (CR stripped, empty ones skipped, each cut to MAX_LINE_LENGTH), then drop
     * the oldest past MAX_LINES.
     *
     * @return int how many lines were kept
     */
    public function append(ServerRun $run, string $source, string $text): int
    {
        if (! in_array($source, ServerRunLog::SOURCES, true)) {
            throw new InvalidArgumentException("Unknown log source [{$source}].");
        }

        $lines = self::lines($text);

        if ($lines === []) {
            return 0;
        }

        $lines = array_slice($lines, -self::MAX_BATCH_LINES);
        $now = now();
        $rows = array_map(fn (string $line): array => [
            'server_run_id' => $run->id,
            'source' => $source,
            // Not valid UTF-8 (a mod printing raw bytes) would fail the insert: replace it.
            'line' => mb_substr(mb_convert_encoding($line, 'UTF-8', 'UTF-8'), 0, self::MAX_LINE_LENGTH),
            'created_at' => $now,
        ], $lines);

        foreach (array_chunk($rows, 500) as $chunk) {
            ServerRunLog::query()->insert($chunk);
        }

        $this->trim($run);

        return count($rows);
    }

    private function trim(ServerRun $run): void
    {
        $cutoff = ServerRunLog::query()
            ->where('server_run_id', $run->id)
            ->orderByDesc('id')
            ->skip(self::MAX_LINES)
            ->value('id');

        if ($cutoff !== null) {
            ServerRunLog::query()->where('server_run_id', $run->id)->where('id', '<=', $cutoff)->delete();
        }
    }

    /**
     * @return Collection<int, ServerRunLog>
     */
    public function after(ServerRun $run, int $afterId, int $limit = 1000): Collection
    {
        return ServerRunLog::query()
            ->where('server_run_id', $run->id)
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'source', 'line', 'created_at']);
    }

    public function prune(): int
    {
        return ServerRunLog::query()->where('created_at', '<', now()->subDays(self::RETENTION_DAYS))->delete();
    }

    /**
     * The usual reasons a server never comes online, read from its log. Null when none match.
     */
    public function diagnose(ServerRun $run): ?string
    {
        $lines = array_values(ServerRunLog::query()
            ->where('server_run_id', $run->id)
            ->orderBy('id')
            ->get(['line'])
            ->map(fn (ServerRunLog $log): string => $log->line)
            ->all());

        return self::explain(implode("\n", self::sinceLastStart($lines)));
    }

    /**
     * Only what Minecraft printed since systemd last started it: an earlier attempt's error
     * (an EULA refusal before the box was ticked) isn't why the latest one failed. A log
     * with no start line (setup failed) is read whole.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function sinceLastStart(array $lines): array
    {
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            if (preg_match('/'.self::SYSTEMD.'Started minecraft-[a-z0-9-]+\.service/', $lines[$i]) === 1) {
                return array_slice($lines, $i);
            }
        }

        return $lines;
    }

    /**
     * systemd's own "Scheduled restart job, restart counter is at N" lines of a run, oldest first.
     *
     * @return Collection<int, string>
     */
    public static function restartLines(ServerRun $run, ?CarbonInterface $since = null): Collection
    {
        /** @var Collection<int, string> $lines */
        $lines = ServerRunLog::query()
            ->where('server_run_id', $run->id)
            ->where('source', 'minecraft')
            ->where('line', 'like', '% systemd[1]: minecraft-%.service: Scheduled restart job%')
            ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))
            ->orderBy('id')
            ->get(['line'])
            ->map(fn (ServerRunLog $log): string => $log->line)
            ->filter(fn (string $line): bool => preg_match('/'.self::SYSTEMD.'minecraft-[a-z0-9-]+\.service: Scheduled restart job/', $line) === 1)
            ->values();

        return $lines;
    }

    /** Minecraft finished starting: "Done (12.345s)! For help, type "help"". */
    public static function reachedDone(string $log): bool
    {
        return preg_match(self::DONE, $log) === 1;
    }

    /**
     * Why a start failed. Nobody can join before "Done"; after it the log also holds what
     * players type, so from there only the Java runtime's own lines count (#7178).
     */
    public static function explain(string $log): ?string
    {
        if (preg_match(self::DONE, $log, $done, PREG_OFFSET_CAPTURE) === 1) {
            $after = preg_grep(self::FROM_JAVA, explode("\n", substr($log, $done[0][1]))) ?: [];
            $log = substr($log, 0, $done[0][1])."\n".implode("\n", $after);
        }

        if (preg_match('/You need to agree to the EULA|eula\.txt.*(eula=false|agree)/i', $log) === 1) {
            return 'Minecraft stopped because the EULA wasn\'t accepted: tick "I accept the Minecraft EULA" in the server\'s settings.';
        }

        if (preg_match('/class file version (\d+)(?:\.\d+)?\).{0,200}?up to (\d+)/s', $log, $m) === 1) {
            $needed = (int) $m[1] - 44;
            $has = (int) $m[2] - 44;

            return "The server jar needs Java {$needed}, but the VPS has Java {$has}: set the server's Java version to {$needed}.";
        }

        if (preg_match('/UnsupportedClassVersionError|compiled by a more recent version of the Java Runtime/', $log) === 1) {
            return 'The server jar needs a newer Java than the VPS has: raise the server\'s Java version.';
        }

        if (preg_match('/Could not reserve enough space|Initial heap size set to a larger value|insufficient memory for the Java Runtime|Cannot allocate memory/', $log) === 1) {
            return 'Java couldn\'t get the memory the start command asks for (-Xms/-Xmx): lower it, or pick a server type with more RAM.';
        }

        if (preg_match('/Unable to access jarfile (\S+)/', $log, $m) === 1) {
            return "The start command's jar ({$m[1]}) isn't in the server folder: upload it in the world zip, or fix the command.";
        }

        if (preg_match('/mvm-start: .*(Permission denied|not found)/', $log, $m) === 1) {
            return "The start command couldn't run ({$m[1]}). For a script, use \"sh run.sh\" as the start command.";
        }

        if (preg_match('/FAILED TO BIND TO PORT|Address already in use/i', $log) === 1) {
            return 'Minecraft couldn\'t open its port: check server-port in server.properties.';
        }

        if (preg_match('/java isn\'t installed/', $log) === 1) {
            return 'Java didn\'t install on the VPS (its first-boot setup failed): see the setup lines in the log.';
        }

        return null;
    }

    /**
     * What the app runs over SSH before deleting a VPS that never came online.
     */
    public static function fallbackCommand(Server $server): string
    {
        $unit = CloudInit::unitName($server);

        return "journalctl -u {$unit} -n 200 -o short-iso --no-pager 2>&1; "
            .'echo "--- systemctl status ---"; systemctl status '.$unit.' --no-pager -n 0 2>&1; '
            .'echo "--- cloud-init (last 40 lines) ---"; tail -n 40 /var/log/cloud-init-output.log 2>&1; true';
    }

    /**
     * The shipper's files (put in DIR, root-only; prepare.sh installs and starts the unit).
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function shipperFiles(Server $server, ServerRun $run, string $token): array
    {
        if (preg_match(Server::SLUG_PATTERN, $server->slug) !== 1) {
            throw new InvalidArgumentException("Refusing a log shipper for slug [{$server->slug}].");
        }

        if (preg_match('/^[A-Za-z0-9]{32,128}$/D', $token) !== 1) {
            throw new InvalidArgumentException('Refusing an odd log token.');
        }

        $url = rtrim((string) config('app.url'), '/').'/runs/'.$run->id.'/log';

        // Forge's default APP_URL is http://, which answers a post with a redirect: every line
        // would be lost (#6574).
        if (app()->isProduction()) {
            $url = (string) preg_replace('/^http:/', 'https:', $url);
        }

        if (preg_match('/^https?:\/\/[A-Za-z0-9.:\[\]-]+\/runs\/\d+\/log$/D', $url) !== 1) {
            throw new InvalidArgumentException('APP_URL must be a plain http(s) address for the log shipper.');
        }

        $unit = CloudInit::unitName($server);

        // curl reads the URL and the token from this file, so neither is ever on a command line.
        $curl = "url = \"{$url}\"\nheader = \"Authorization: Bearer {$token}\"\nheader = \"Content-Type: text/plain; charset=utf-8\"\n";

        $script = <<<'SH'
            #!/bin/sh
            # Minecraft VPS Manager (#5367, #6574): send what's new in the setup output, prepare.sh's
            # output and this server's journal to the app every 2 s, oldest first, in batches that
            # always fit the app's limit. Root only; stops when the app says the run is over (410).
            # Any other refusal is tried again: one bad answer must not end the log.
            set -u
            L=/root/.mvm-log
            SH
            ."\nUNIT='{$unit}'\nBATCH=".self::SHIP_BATCH_ENTRIES."\nMAXLEN=".self::MAX_LINE_LENGTH."\n"
            .<<<'SH'
            idle=0
            post() {
                code=$(curl --config "$L/curl.conf" --silent --max-time 30 -o /dev/null -w '%{http_code}' \
                    -H "X-MVM-Source: $1" --data-binary "@$2" 2>/dev/null)
                # What the app reads over SSH to say why nothing arrived.
                printf '%s' "${code:-000}" > "$L/last-code"
                idle=0
                case "$code" in 410) exit 0 ;; esac
            }
            # ship_file <source> <file>: the whole lines past the last one sent.
            ship_file() {
                [ -f "$2" ] || return 0
                pos=$(cat "$L/$1.pos" 2>/dev/null || echo 0)
                size=$(stat -c %s "$2")
                if [ "$size" -lt "$pos" ]; then pos=0; fi
                [ "$size" -gt "$pos" ] || return 0
                tail -c "+$((pos + 1))" "$2" | head -c 200000 > "$L/part"
                # The last line may still be being written.
                if [ "$(tail -c 1 "$L/part" | wc -l)" = 0 ] && [ "$(wc -l < "$L/part")" != 0 ]; then
                    sed '$d' "$L/part" > "$L/whole" && mv "$L/whole" "$L/part"
                elif [ "$(wc -l < "$L/part")" = 0 ] && [ "$(stat -c %s "$L/part")" -lt 200000 ]; then
                    return 0
                fi
                next=$((pos + $(stat -c %s "$L/part")))
                # The world's own files are for the app, not for the log.
                grep -a -v '^mvmfile ' "$L/part" | cut -b "1-$MAXLEN" > "$L/batch"
                code=204
                if [ -s "$L/batch" ]; then post "$1" "$L/batch"; fi
                case "$code" in
                    2*|413) printf '%s' "$next" > "$L/$1.pos"
                        if [ "$size" -gt "$next" ]; then more=1; fi ;;
                esac
            }
            : > "$L/empty"
            while :; do
                more=0
                ship_file setup /var/log/cloud-init-output.log
                ship_file prepare "$L/prepare.log"
                # The oldest BATCH entries after the cursor (-n with --after-cursor reads
                # forward; without a cursor, +BATCH is the unit's oldest).
                if [ -s "$L/cursor" ]; then
                    journalctl -q -u "$UNIT" -o short-iso --no-pager --show-cursor --after-cursor "$(cat "$L/cursor")" -n "$BATCH" > "$L/raw" 2>/dev/null
                else
                    journalctl -q -u "$UNIT" -o short-iso --no-pager --show-cursor -n "+$BATCH" > "$L/raw" 2>/dev/null
                fi
                cursor=$(sed -n 's/^-- cursor: //p' "$L/raw" | tail -n 1)
                # Each line cut to MAXLEN bytes (the app keeps no more), so BATCH lines fit.
                sed '/^-- cursor: /d' "$L/raw" | cut -b "1-$MAXLEN" > "$L/batch"
                if [ -s "$L/batch" ]; then
                    post minecraft "$L/batch"
                    case "$code" in
                        # 413 can only be a batch of multi-line entries: skip it rather than
                        # retry it for ever, which stopped every later line reaching the app.
                        2*|413)
                            [ -n "$cursor" ] && printf '%s' "$cursor" > "$L/cursor"
                            # A full batch: more are waiting, so send again straight away.
                            [ "$(grep -c '' "$L/raw")" -gt "$BATCH" ] && more=1 ;;
                    esac
                fi
                [ "$more" = 1 ] && continue
                sleep 2
                # Quiet is fine, but the app has to know it's still here.
                idle=$((idle + 1))
                if [ "$idle" -ge 5 ]; then post minecraft "$L/empty"; fi
            done

            SH;

        $unitFile = <<<'UNIT'
            [Unit]
            Description=Minecraft VPS Manager log shipper
            After=network-online.target
            Wants=network-online.target

            [Service]
            ExecStart=/bin/sh /root/.mvm-log/ship.sh
            Restart=on-failure
            RestartSec=10

            [Install]
            WantedBy=multi-user.target

            UNIT;

        return [
            self::DIR.'/ship.sh' => [$script, 0700],
            self::DIR.'/curl.conf' => [$curl, 0600],
            self::DIR.'/'.self::SHIPPER_UNIT => [$unitFile, 0644],
        ];
    }
}
