<?php

namespace App\Servers;

use App\Enums\RunStatus;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The file manager while the server runs (#6496): the folder on the run's own VPS, changed at
 * once. The stop saves it with the world. FileManager is the one for a stopped server.
 *
 * Root only carries a new file's contents over (SFTP, into its own folder). Everything in the
 * server folder is done by SCRIPT as the minecraft user, so what it makes belongs to that user,
 * and a link a plugin put there can never lead to more than Minecraft itself can reach.
 */
class LiveFiles
{
    /** New contents wait here, readable by root only. */
    public const STAGE_DIR = WorldSync::DIR.'/live';

    /** SCRIPT's exit code when it won't do something: its output is the reason. */
    public const EXIT_REFUSED = 40;

    /** SCRIPT's exit code when the file isn't the version it was told to replace (#6753). */
    public const EXIT_CONFLICT = 41;

    /** The version of a file that isn't there, and the one that matches whatever is. */
    private const NO_FILE = 'none';

    private const ANY = 'any';

    /** Files Minecraft holds open or writes again by itself: a change is lost or breaks the world. */
    private const IN_USE = '/(?:\.(?:mca|mcr|mcc)|(?:^|\/)(?:level\.dat(?:_old)?|session\.lock)|(?:^|\/)(?:playerdata|data)\/[^\/]+\.dat(?:_old)?)$/i';

    /**
     * sh -c SCRIPT mvm-files <what> <server folder> <path> <bytes> <version>, new contents on
     * stdin. No single quotes in it: it's one quoted argument.
     *
     * put replaces only the version it was given (a SHA-256, "none" for no file, "any" for no
     * check), looked at right before the new file is moved over it.
     *
     * place() goes into the folder the path is in, and only if no part of the way there is a
     * link. From then on it works on names in that folder, so nothing can be swapped under it.
     */
    public const SCRIPT = <<<'SH'
        set -u
        refuse() { echo "$1"; exit 40; }
        cd -P -- "$2" 2>/dev/null || refuse "The server folder is not on the VPS."
        D=$(pwd -P)
        P=$3
        N=$4
        V=$5
        b=${P##*/}
        into() {
            cd -P -- "$1" 2>/dev/null || refuse "There is no folder ${1#"$D"/} on the server."
            [ "$(pwd -P)" = "$1" ] || refuse "${1#"$D"/} goes through a link, and the file manager does not follow links."
        }
        place() { case $P in */*) into "$D/${P%/*}" ;; esac; }
        no_link() { if [ -L "./$b" ]; then refuse "$b is a link, and the file manager does not follow links."; fi; }
        case $1 in
            list)
                if [ -n "$P" ]; then into "$D/$P"; fi
                printf "ok:"
                find . -mindepth 1 -maxdepth 1 -printf "%y %s %f\0" | base64 -w 0
                echo
                ;;
            read)
                place
                no_link
                [ -f "./$b" ] || refuse "There is no file $P."
                [ "$(stat -c %s -- "./$b")" -le "$N" ] || refuse "$b is too big to open here (the limit is $((N / 1024)) KB)."
                printf "ok:"
                head -c "$((N + 1))" -- "./$b" | base64 -w 0
                echo
                ;;
            get)
                place
                no_link
                [ -f "./$b" ] || refuse "There is no file $P."
                s=$(stat -c %s -- "./$b")
                [ "$s" -le "$N" ] || refuse "$b is too big to download here (the limit is $((N / 1048576)) MB)."
                # Its bytes as they are, after a line with how many.
                echo "ok:$s"
                head -c "$s" -- "./$b"
                ;;
            put)
                place
                no_link
                if [ -d "./$b" ]; then refuse "$b is a folder, so a file can not have that name."; fi
                t=$(mktemp ./.mvm-XXXXXXXX) || refuse "Could not write in that folder."
                trap "rm -f -- $t" EXIT
                cat > "$t" || refuse "Could not write $b: the disk may be full."
                [ "$(stat -c %s -- "$t")" = "$N" ] || refuse "$b did not arrive whole. Nothing was changed."
                if [ -e "./$b" ]; then chmod --reference="./$b" -- "$t"; else chmod 644 -- "$t"; fi
                if [ "$V" != any ]; then
                    no_link
                    h=none
                    if [ -f "./$b" ]; then
                        h=$(sha256sum < "./$b") || refuse "Could not read $b."
                        h=${h%% *}
                    elif [ -e "./$b" ]; then
                        refuse "$b is not an ordinary file."
                    fi
                    n=$(sha256sum < "$t")
                    # The same contents are no conflict: a save that got through, sent again.
                    if [ "$h" != "$V" ] && [ "$h" != "${n%% *}" ]; then echo "conflict:$h"; exit 41; fi
                fi
                mv -fT -- "$t" "./$b" || refuse "Could not write $b."
                echo "ok:"
                ;;
            folder)
                place
                if [ -e "./$b" ] || [ -L "./$b" ]; then refuse "$b is already there."; fi
                mkdir -- "./$b" || refuse "Could not make the folder $b."
                echo "ok:"
                ;;
            delete)
                place
                no_link
                [ -e "./$b" ] || refuse "There is no $P."
                if [ -d "./$b" ] && [ -n "$(find "./$b" \( -iname "*.mca" -o -iname "*.mcr" -o -iname "*.mcc" -o -iname "level.dat" -o -iname "level.dat_old" -o -iname "session.lock" -o -ipath "*/playerdata/*.dat" -o -ipath "*/data/*.dat" \) -print -quit)" ]; then
                    refuse "$b holds world files Minecraft is using. Stop the server first to delete it."
                fi
                rm -rf -- "./${b:?}" || refuse "Could not delete all of $b."
                echo "ok:"
                ;;
        esac
        SH;

    public function __construct(
        private readonly RemoteShell $shell,
        private readonly RunLog $log,
    ) {}

    /**
     * The run whose folder can be used now: online, and not in the middle of an update.
     */
    public static function runOf(Server $server): ?ServerRun
    {
        $run = $server->activeRun()->first();

        return $run !== null && self::isOpen($run) ? $run : null;
    }

    private static function isOpen(ServerRun $run): bool
    {
        // An update that hasn't reached "Done" is thrown away when it fails, edits and all.
        return $run->status === RunStatus::Online && $run->ipv4 !== null && ! $run->maintenance && ! $run->isUnprovenUpdate();
    }

    /**
     * @return array{folder: string, entries: list<array{name: string, path: string, folder: bool, size: int|null, change: null, usable: bool, link: bool}>}
     *
     * @throws FileRefused
     */
    public function list(ServerRun $run, string $folder): array
    {
        $folder = $folder === '' ? '' : FileManager::cleanPath($folder);
        $entries = [];

        foreach (explode("\0", $this->run($run, 'list', $folder)) as $line) {
            if (preg_match('/^(\S) (\d+) (.+)$/s', $line, $m) !== 1) {
                continue;
            }

            [, $type, $size, $name] = $m;
            $path = ($folder === '' ? '' : $folder.'/').$name;

            $entries[] = [
                'name' => mb_scrub($name, 'UTF-8'),
                'path' => mb_scrub($path, 'UTF-8'),
                'folder' => $type === 'd',
                'size' => $type === 'f' ? (int) $size : null,
                'change' => null,
                'usable' => in_array($type, ['d', 'f'], true) && FileManager::isClean($path),
                'link' => $type === 'l',
            ];
        }

        usort($entries, fn (array $a, array $b): int => [$b['folder'], mb_strtolower($a['name'])] <=> [$a['folder'], mb_strtolower($b['name'])]);

        return ['folder' => $folder, 'entries' => $entries];
    }

    /**
     * @return array{path: string, contents: string, version: string, note: string|null}
     *
     * @throws FileRefused
     */
    public function read(ServerRun $run, string $path): array
    {
        $path = FileManager::cleanPath($path);
        FileManager::assertTextName($path);
        $contents = $this->run($run, 'read', $path, FileManager::MAX_TEXT_BYTES);

        if (! FileManager::isText($contents)) {
            throw new FileRefused(basename($path).' isn\'t a text file.');
        }

        return ['path' => $path, 'contents' => $contents, 'version' => hash('sha256', $contents), 'note' => FileManager::note($path)];
    }

    /**
     * Any file, copied to the app's disk: delete it after sending (#6765). Minecraft may be
     * writing it, so a world file can be of one moment and the rest of the next.
     *
     * @return string where the copy is
     *
     * @throws FileRefused
     */
    public function download(ServerRun $run, string $path): string
    {
        $path = FileManager::cleanPath($path);
        $max = FileManager::maxDownloadMb() * 1024 * 1024;
        $sent = FileManager::localCopy(function ($to) use ($run, $path, $max): void {
            // The size line, or why it was refused, fits in the extra.
            $exit = $this->remote(fn (): int => $this->shell->stream((string) $run->ipv4, $this->command($run, 'get', $path, $max).' < /dev/null', 120, $to, $max + 4096, $run->ssh_private_key, $run->ssh_host_key));

            if ($exit !== 0) {
                fflush($to);
                $said = trim(mb_scrub((string) file_get_contents(stream_get_meta_data($to)['uri'] ?? '', length: 500), 'UTF-8'));

                throw new FileRefused($exit === self::EXIT_REFUSED ? $said : 'The VPS couldn\'t send that file. Try again.');
            }
        });

        try {
            return FileManager::localCopy(function ($to) use ($sent): void {
                $from = fopen($sent, 'rb');
                $line = $from === false ? false : fgets($from, 40);

                if ($from === false || $line === false || preg_match('/^ok:(\d+)$/', $line, $m) !== 1 || stream_copy_to_stream($from, $to) !== (int) $m[1]) {
                    throw new FileRefused('That file changed while it was being sent, or didn\'t arrive whole. Try again.');
                }
            });
        } finally {
            @unlink($sent);
        }
    }

    /**
     * @param  string  $version  SHA-256 of the file as the page opened it, '' for one that wasn't there
     *
     * @throws FileConflict when it has changed since (#6753), by Minecraft itself too
     * @throws FileRefused
     */
    public function write(ServerRun $run, User $by, string $path, string $contents, string $version): void
    {
        $path = FileManager::cleanPath($path);
        FileManager::assertSavableText($contents);
        self::assertNotInUse($path);

        $this->change($run, $by, 'put', $path, function () use ($run, $by, $path, $contents, $version): void {
            $stage = self::newStage();
            $this->remote(fn () => $this->shell->putFiles((string) $run->ipv4, [$stage => [$contents, 0600]], $run->ssh_private_key, $run->ssh_host_key));
            $this->run($run, 'put', $path, strlen($contents), $stage, $version === '' ? self::NO_FILE : $version);
            $this->remember($run, $by, $path, hash('sha256', $contents));
        });
    }

    /**
     * @param  bool  $replace  the admin said a file with this name may be replaced (#6754)
     *
     * @throws FileConflict when there's one and they didn't
     * @throws FileRefused
     */
    public function upload(ServerRun $run, User $by, string $folder, UploadedFile $file, bool $replace = false): void
    {
        $path = FileManager::cleanPath(($folder === '' ? '' : $folder.'/').$file->getClientOriginalName());
        self::assertNotInUse($path);
        $local = $file->getRealPath();

        if ($local === false) {
            throw new FileRefused('The upload didn\'t arrive.');
        }

        $this->change($run, $by, 'put', $path, function () use ($run, $by, $path, $local, $replace): void {
            $stage = self::newStage();
            $this->remote(fn () => $this->shell->putLocalFile((string) $run->ipv4, $local, $stage, $run->ssh_private_key, $run->ssh_host_key));
            $this->run($run, 'put', $path, (int) filesize($local), $stage, $replace ? self::ANY : self::NO_FILE);
            $this->remember($run, $by, $path, (string) hash_file('sha256', $local));
        });
    }

    /**
     * @throws FileRefused
     */
    public function makeFolder(ServerRun $run, User $by, string $path): void
    {
        $path = FileManager::cleanPath($path);
        $this->change($run, $by, 'folder', $path, fn () => $this->run($run, 'folder', $path));
    }

    /**
     * @throws FileRefused
     */
    public function delete(ServerRun $run, User $by, string $path): void
    {
        $path = FileManager::cleanPath($path);
        self::assertNotInUse($path);
        $this->change($run, $by, 'delete', $path, function () use ($run, $by, $path): void {
            $this->run($run, 'delete', $path);
            $this->remember($run, $by, $path, '');
        });
    }

    /**
     * Restart Minecraft on the same VPS, so it reads the changed files. systemd stops it the
     * normal way (it saves the world) and starts it again; this doesn't wait for that. The run
     * shows as restarting until the watchdog's ping is answered, and it isn't counted as a crash.
     *
     * @throws FileRefused
     */
    public function restart(ServerRun $run, User $by): void
    {
        $this->assertOpen($run);

        if (! Cache::add("mvm:manual-restart:{$run->id}", 1, 60)) {
            throw new FileRefused('Minecraft was restarted less than a minute ago. Give it a moment.');
        }

        $result = $this->remote(fn (): ShellResult => $this->shell->run((string) $run->ipv4, CloudInit::restartSoonCommand($run->server), 30, $run->ssh_private_key, $run->ssh_host_key));

        if (! $result->succeeded()) {
            Cache::forget("mvm:manual-restart:{$run->id}");

            throw new FileRefused('The VPS refused the restart: '.mb_substr(trim($result->output), -300));
        }

        $run->unresponsive_since = now();
        $run->restarting_since = now();
        $run->save();
        $this->log->append($run, 'watchdog', "{$by->name} restarted Minecraft from the file manager.");
    }

    /**
     * @throws FileRefused
     */
    private static function assertNotInUse(string $path): void
    {
        if (preg_match(self::IN_USE, $path) === 1) {
            throw new FileRefused(basename($path).' is a world file Minecraft is using. Stop the server first to change it.');
        }
    }

    /**
     * @throws FileRefused
     */
    private function assertOpen(ServerRun $run): void
    {
        if (! self::isOpen($run->refresh())) {
            throw new FileRefused("{$run->server->name} isn't online any more. Reload the page.");
        }
    }

    /**
     * @param  Closure(): mixed  $do
     *
     * @throws FileRefused
     */
    private function change(ServerRun $run, User $by, string $what, string $path, Closure $do): void
    {
        try {
            Cache::lock("mvm:files:{$run->server_id}", 180)->block(10, function () use ($run, $do): void {
                $this->assertOpen($run);
                $do();
            });
        } catch (LockTimeoutException) {
            throw new FileRefused('Someone else is changing these files right now. Try again.');
        }

        Log::info('File changed on a running server', ['server' => $run->server->slug, 'run' => $run->id, 'action' => $what, 'path' => $path, 'by' => $by->id]);

        PackUpdates::rememberEdits($run->server_id, [$path]);

        // A stop that began meanwhile may have packed the folder already.
        if (! self::isOpen($run->refresh())) {
            throw new FileRefused('The server began to stop during this change, so the saved world may not have it. Check the file once it has stopped.');
        }
    }

    /**
     * Who made this version of the file, so a conflict can name them (#6753). Only a hint: a
     * change by Minecraft or a plugin has another version, and then nobody is named.
     */
    private function remember(ServerRun $run, User $by, string $path, string $version): void
    {
        Cache::put(self::authorKey($run, $path), ['version' => $version, 'by' => $by->name, 'at' => now()->toIso8601String()], now()->addDays(2));
    }

    private static function authorKey(ServerRun $run, string $path): string
    {
        return "mvm:live-file:{$run->id}:".sha1($path);
    }

    private static function conflict(ServerRun $run, string $path, string $version): FileConflict
    {
        $last = Cache::get(self::authorKey($run, $path));
        $known = is_array($last) && $last['version'] === $version;

        return new FileConflict($path, $version, $known ? $last['by'] : null, $known ? $last['at'] : null);
    }

    private static function newStage(): string
    {
        return self::STAGE_DIR.'/'.Str::lower(Str::random(20));
    }

    /**
     * SCRIPT as the minecraft user, without its stdin.
     *
     * @throws FileRefused
     */
    private function command(ServerRun $run, string $what, string $path, int $bytes, string $version = self::ANY): string
    {
        $slug = $run->server->slug;

        if (preg_match(Server::SLUG_PATTERN, $slug) !== 1) {
            throw new FileRefused('This server\'s slug can\'t be used in a command.');
        }

        return 'runuser -u minecraft -- sh -c '.WorldSync::quote(self::SCRIPT).' mvm-files '.$what.' '
            .WorldSync::quote(CloudInit::BASE_DIR.'/'.$slug).' '.WorldSync::quote($path).' '.$bytes.' '.WorldSync::quote($version);
    }

    /**
     * Run SCRIPT on the VPS and give back what it answered.
     *
     * @throws FileRefused
     */
    private function run(ServerRun $run, string $what, string $path, int $bytes = 0, ?string $stage = null, string $version = self::ANY): string
    {
        $command = $this->command($run, $what, $path, $bytes, $version);

        // Root's shell opens the new contents; the minecraft user only gets to read them.
        $command .= $stage === null ? ' < /dev/null' : " < {$stage}; c=\$?; rm -f {$stage}; exit \$c";

        $result = $this->remote(fn (): ShellResult => $this->shell->run((string) $run->ipv4, $command, 60, $run->ssh_private_key, $run->ssh_host_key));

        if ($result->exitCode === self::EXIT_REFUSED) {
            throw new FileRefused(mb_substr(mb_scrub(trim($result->output), 'UTF-8'), -500));
        }

        if ($result->exitCode === self::EXIT_CONFLICT && preg_match('/^conflict:(none|[0-9a-f]{64})$/m', $result->output, $m) === 1) {
            throw self::conflict($run, $path, $m[1] === self::NO_FILE ? '' : $m[1]);
        }

        if (! $result->succeeded() || preg_match('/^ok:([A-Za-z0-9+\/=]*)$/m', $result->output, $m) !== 1) {
            Log::warning("Run {$run->id}: file manager '{$what}' failed (exit {$result->exitCode}): ".mb_substr(mb_scrub($result->output, 'UTF-8'), -500));

            throw new FileRefused('The VPS couldn\'t do that: '.mb_substr(mb_scrub(trim($result->output), 'UTF-8'), -300));
        }

        return (string) base64_decode($m[1], true);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     *
     * @throws FileRefused
     */
    private function remote(Closure $do): mixed
    {
        try {
            return $do();
        } catch (RemoteShellException $e) {
            throw new FileRefused("Couldn't reach the server's folder: {$e->getMessage()}", previous: $e);
        }
    }
}
