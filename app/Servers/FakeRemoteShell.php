<?php

namespace App\Servers;

use App\WorldStorage\ArchiveFormat;
use App\WorldStorage\WorldStorage;
use Illuminate\Contracts\Cache\Repository;
use ZipArchive;

/**
 * Stands in for SshRemoteShell in tests and E2E. Every command succeeds unless a test calls
 * `failWith()` (a non-zero exit, every command), `failMatching()` (only commands containing
 * some text) or `unreachable()` (no connection). Commands and written files are recorded in
 * the cache, so a test can check what was run.
 *
 * The world scripts (#5288) act like a real VPS would: prepare.sh says "prepared", and
 * save.sh writes a small zip to the (fake) world storage at the path it was given and prints
 * its size and SHA-256, unless `emptyWorld()` makes it report an empty folder.
 */
class FakeRemoteShell implements RemoteShell
{
    private const KEY = 'fake-shell';

    /** The server.properties a fake save holds and reports. */
    public const SAVED_PROPERTIES = "motd=fake\ndifficulty=easy\nmax-players=20\nlevel-seed=42\n";

    /** The journal of a Minecraft that finished starting. */
    public const DONE = "2026-12-22T18:00:00+00:00 vps systemd[1]: Started minecraft-fake.service - Minecraft server fake.\n"
        ."2026-12-22T18:00:31+00:00 vps mvm-start[812]: [18:00:31] [Server thread/INFO]: Done (12.345s)! For help, type \"help\"\n";

    public function __construct(private readonly Repository $cache) {}

    public function run(string $host, string $command, int $timeoutSeconds, ?string $privateKey = null, ?string $hostKey = null): ShellResult
    {
        $state = $this->state();
        $state['commands'][] = ['host' => $host, 'command' => $command];
        // Which key logged in (so a test can check it was the run's), kept apart from
        // `commands` so the existing assertions on host + command stay as they were.
        $state['keys'][] = $privateKey;
        $state['host_keys'][] = $hostKey;
        $state['timeouts'][] = $timeoutSeconds;
        $this->cache->forever(self::KEY, $state);

        if ($state['unreachable'] !== null) {
            throw new RemoteShellException($state['unreachable']);
        }

        foreach ($state['fail_matching'] as [$needle, $exit, $output]) {
            if (str_contains($command, $needle)) {
                return new ShellResult($exit, $output);
            }
        }

        if ($state['exit'] !== 0) {
            return new ShellResult($state['exit'], $state['output']);
        }

        if (str_starts_with($command, 'date +%s; systemctl show -p ActiveState')) {
            $unit = $state['unit'];

            return new ShellResult(0, implode("\n", [
                (string) now()->getTimestamp(),
                "ActiveState={$unit['active']}",
                "SubState={$unit['sub']}",
                "Result={$unit['result']}",
                "ExecMainStatus={$unit['exit']}",
                'ActiveEnterTimestamp='.($unit['active'] === 'active' ? '@'.(now()->getTimestamp() - $unit['uptime']) : ''),
                $unit['listening'] ? '1' : '0',
            ])."\n");
        }

        if (str_starts_with($command, 'journalctl -u minecraft-') && str_contains($command, '-n 2000')) {
            return new ShellResult(0, $state['journal']);
        }

        if (str_contains($command, LogPuller::MARK) && $state['pull'] !== null) {
            return new ShellResult(0, $state['pull']);
        }

        if (preg_match("/ mvm-files (\\w+) '[^']*' '((?:[^']|'\\\\'')*)' (\\d+) '(\\w+)' < (\\S+?)(?:;|$)/", $command, $m) === 1) {
            return $this->liveFiles($host, $m[1], str_replace("'\\''", "'", $m[2]), $m[5], $m[4]);
        }

        if ($command === WorldSync::PREPARE_COMMAND) {
            // A fresh VPS: nothing was changed on it yet.
            unset($state['live'][$host]);
            $this->cache->forever(self::KEY, $state);

            // E2E (#6115): an update of a server with this slug fails, like a bad download would.
            $script = (string) $this->lastPrepareScript($host, $state['files']);

            if (str_contains($script, "DIR='/opt/minecraft/broken-update'\n")
                && str_contains($script, "echo 'Updating to ")) {
                return new ShellResult(24, "server.jar doesn't match the sha1 its source published: not installing it.\n");
            }

            return new ShellResult(0, $this->importReport($host, $state['files'])."prepared\n");
        }

        if (preg_match('#^'.preg_quote(WorldSync::SAVE_COMMAND, '#')." '([^']+)'$#", $command, $m) === 1) {
            return $this->save($m[1], $state['empty_world'], $state['mods'], [...$this->changedFiles($host, $state['files']), ...($state['live'][$host] ?? [])], $state['level']);
        }

        return new ShellResult(0, "result=success\n");
    }

    public function stream(string $host, string $command, int $timeoutSeconds, $to, int $maxBytes, ?string $privateKey = null, ?string $hostKey = null): int
    {
        $result = $this->run($host, $command, $timeoutSeconds, $privateKey, $hostKey);

        if (strlen($result->output) > $maxBytes) {
            throw new RemoteShellException("{$host} sent more than it said it would.");
        }

        fwrite($to, $result->output);

        return $result->exitCode;
    }

    public function putFiles(string $host, array $files, ?string $privateKey = null, ?string $hostKey = null): void
    {
        $state = $this->state();

        if ($state['unreachable'] !== null) {
            throw new RemoteShellException($state['unreachable']);
        }

        foreach ($files as $path => [$contents, $mode]) {
            $state['files'][] = ['host' => $host, 'path' => $path, 'contents' => $contents, 'mode' => $mode];
        }

        $this->cache->forever(self::KEY, $state);
    }

    public function putLocalFile(string $host, string $localPath, string $path, ?string $privateKey = null, ?string $hostKey = null): void
    {
        $this->putFiles($host, [$path => [(string) file_get_contents($localPath), 0600]], $privateKey, $hostKey);
    }

    public function failWith(int $exitCode, string $output): void
    {
        $this->cache->forever(self::KEY, [...$this->state(), 'exit' => $exitCode, 'output' => $output]);
    }

    /**
     * Fail only commands that contain $needle (e.g. WorldSync::SAVE_COMMAND).
     */
    public function failMatching(string $needle, int $exitCode, string $output): void
    {
        $state = $this->state();
        $state['fail_matching'][] = [$needle, $exitCode, $output];
        $this->cache->forever(self::KEY, $state);
    }

    public function unreachable(string $message = 'Connection timed out'): void
    {
        $this->cache->forever(self::KEY, [...$this->state(), 'unreachable' => $message]);
    }

    /**
     * save.sh finds an empty server folder (Minecraft never wrote anything).
     */
    public function emptyWorld(): void
    {
        $this->cache->forever(self::KEY, [...$this->state(), 'empty_world' => true]);
    }

    /**
     * Forget what was run and written so far (e.g. the start's prepare.sh), keeping the
     * failure settings, so a test can look at the stop alone.
     */
    /**
     * What the health check (CrashGuard) reports about the Minecraft unit. Default: running
     * for an hour and listening.
     */
    public function unit(string $active = 'active', string $sub = 'running', int $uptime = 3600, bool $listening = true, string $result = 'success', string $exit = '0'): void
    {
        $this->cache->forever(self::KEY, [...$this->state(), 'unit' => compact('active', 'sub', 'uptime', 'listening', 'result', 'exit')]);
    }

    /**
     * What Minecraft has printed (#6115, an update waits for "Done"). Default: it finished starting.
     */
    public function journal(string $output): void
    {
        $this->cache->forever(self::KEY, [...$this->state(), 'journal' => $output]);
    }

    /**
     * The mods a Fabric server's save lists (#6115).
     *
     * @param  array<string, string>  $mods  file name => SHA-512
     */
    public function mods(array $mods): void
    {
        $this->cache->forever(self::KEY, [...$this->state(), 'mods' => $mods]);
    }

    /**
     * What the VPS answers when the app reads the journal itself (#6574, LogPuller).
     */
    public function pullable(string $output): void
    {
        $this->cache->forever(self::KEY, [...$this->state(), 'pull' => $output]);
    }

    /**
     * The level.dat a save reports (#6553). Default: none.
     */
    public function level(string $contents): void
    {
        $this->cache->forever(self::KEY, [...$this->state(), 'level' => base64_encode($contents)]);
    }

    public function forget(): void
    {
        $this->cache->forever(self::KEY, [...$this->state(), 'commands' => [], 'keys' => [], 'host_keys' => [], 'timeouts' => [], 'files' => []]);
    }

    public function succeed(): void
    {
        $this->cache->forever(self::KEY, [...$this->state(), 'exit' => 0, 'output' => '', 'unreachable' => null, 'fail_matching' => []]);
    }

    /**
     * @return list<array{host: string, command: string}>
     */
    public function commands(): array
    {
        return $this->state()['commands'];
    }

    /**
     * The private key each command logged in with, in the same order as commands().
     *
     * @return list<string|null>
     */
    public function keys(): array
    {
        return $this->state()['keys'];
    }

    /**
     * The host key each command was pinned to (#5527), in the same order as commands().
     *
     * @return list<string|null>
     */
    public function hostKeys(): array
    {
        return $this->state()['host_keys'];
    }

    /**
     * The timeout each command was given, in seconds, in the same order as commands().
     *
     * @return list<int>
     */
    public function timeouts(): array
    {
        return $this->state()['timeouts'];
    }

    /**
     * @return list<array{host: string, path: string, contents: string, mode: int}>
     */
    public function files(): array
    {
        return $this->state()['files'];
    }

    /**
     * An import's first start (#6092): like the real prepare.sh, report the downloaded zip's
     * SHA-256 and its own files when the script was written to work them out.
     *
     * @param  list<array{host: string, path: string, contents: string, mode: int}>  $files
     */
    private function importReport(string $host, array $files): string
    {
        $script = $this->lastPrepareScript($host, $files);

        if ($script === null || ! str_contains($script, 'echo "world_sha256=$sum"') || preg_match("/^P='([^']+)'$/m", $script, $m) !== 1) {
            return '';
        }

        $disk = app(WorldStorage::class)->disk();

        if (! $disk->exists($m[1])) {
            return '';
        }

        $bytes = (string) $disk->get($m[1]);
        $local = tempnam(sys_get_temp_dir(), 'mvm-fake-prepare');
        file_put_contents($local, $bytes);
        $report = 'world_sha256='.hash('sha256', $bytes)."\n";

        foreach (ArchiveFormat::serverFiles($local) as $name => $contents) {
            $report .= "mvmfile {$name} ".base64_encode($contents)."\n";
        }

        @unlink($local);

        return $report;
    }

    /**
     * @param  list<array{host: string, path: string, contents: string, mode: int}>  $files
     */
    private function lastPrepareScript(string $host, array $files): ?string
    {
        $script = null;

        foreach ($files as $file) {
            if ($file['host'] === $host && $file['path'] === WorldSync::DIR.'/prepare.sh') {
                $script = $file['contents'];
            }
        }

        return $script;
    }

    /**
     * What the file manager's changes (#6116) in the last prepare.sh leave behind, like the real
     * script would: path => contents, false for something deleted. A folder ends in "/".
     *
     * @param  list<array{host: string, path: string, contents: string, mode: int}>  $files
     * @return array<string, string|false>
     */
    private function changedFiles(string $host, array $files): array
    {
        preg_match_all("/^change_(write|upload|folder|delete) (?:(\\d+) )?(?:'([^']+)' \\d+ [0-9a-f]{64} )?'((?:[^'\\n]|'\\\\'')+)'$/m", (string) $this->lastPrepareScript($host, $files), $calls, PREG_SET_ORDER);
        $contents = array_column($files, 'contents', 'path');
        $changed = [];

        foreach ($calls as [, $what, $id, $stored, $path]) {
            $path = str_replace("'\\''", "'", $path);

            $changed[$what === 'folder' ? $path.'/' : $path] = match ($what) {
                'write' => $contents[FileChanges::DIR.'/'.$id] ?? '',
                'upload' => (string) app(WorldStorage::class)->disk()->get($stored),
                'folder' => '',
                'delete' => false,
            };
        }

        return $changed;
    }

    /**
     * The file manager on a running server (#6496, LiveFiles): the folder prepare.sh left, with
     * what was changed since. LiveFiles::SCRIPT itself is tested with a real sh.
     */
    private function liveFiles(string $host, string $what, string $path, string $stage, string $version): ShellResult
    {
        $state = $this->state();
        $live = $state['live'][$host] ?? [];
        $files = ['world/level.dat' => 'level', 'server.properties' => self::SAVED_PROPERTIES, ...$this->changedFiles($host, $state['files']), ...$live];

        // A delete takes everything in the folder with it, whichever came first in the list.
        foreach (array_keys($files, false, true) as $gone) {
            $files = array_filter($files, fn (string|false $contents, string $name): bool => $contents !== false && (isset($live[$name]) || ! str_starts_with($name, $gone.'/')), ARRAY_FILTER_USE_BOTH);
        }

        $inside = array_filter(array_keys($files), fn (string $name): bool => $path === '' || str_starts_with($name, $path.'/'));

        if ($what === 'list') {
            $entries = [];

            foreach ($inside as $name) {
                $rest = $path === '' ? $name : substr($name, strlen($path) + 1);

                if ($rest !== '') {
                    $parts = explode('/', $rest);
                    $entries[$parts[0]] = isset($parts[1]) ? "d 4096 {$parts[0]}" : 'f '.strlen((string) $files[$name])." {$parts[0]}";
                }
            }

            return new ShellResult(0, 'ok:'.base64_encode(implode("\0", $entries))."\n");
        }

        if ($what === 'read') {
            return isset($files[$path])
                ? new ShellResult(0, 'ok:'.base64_encode((string) $files[$path])."\n")
                : new ShellResult(LiveFiles::EXIT_REFUSED, "There is no file {$path}.\n");
        }

        if ($what === 'get') {
            return isset($files[$path])
                ? new ShellResult(0, 'ok:'.strlen((string) $files[$path])."\n".$files[$path])
                : new ShellResult(LiveFiles::EXIT_REFUSED, "There is no file {$path}.\n");
        }

        if ($what === 'put') {
            $new = array_column($state['files'], 'contents', 'path')[$stage] ?? '';
            $now = isset($files[$path]) ? hash('sha256', (string) $files[$path]) : 'none';

            if ($version !== 'any' && $now !== $version && $now !== hash('sha256', $new)) {
                return new ShellResult(LiveFiles::EXIT_CONFLICT, "conflict:{$now}\n");
            }

            $live[$path] = $new;
        } elseif ($what === 'folder') {
            $live[$path.'/'] = '';
        } else {
            $live = array_filter($live, fn (string $name): bool => ! str_starts_with($name, $path.'/'), ARRAY_FILTER_USE_KEY);
            $live[$path] = false;

            foreach ($inside as $name) {
                $live[$name] = false;
            }
        }

        $state['live'][$host] = $live;
        $this->cache->forever(self::KEY, $state);

        return new ShellResult(0, "ok:\n");
    }

    /**
     * @param  array<string, string>|null  $mods
     * @param  array<string, string|false>  $changed
     */
    private function save(string $path, bool $empty, ?array $mods, array $changed, ?string $level): ShellResult
    {
        if ($empty) {
            return new ShellResult(0, "empty=1\n");
        }

        $bytes = $this->fakeWorldZip($changed);
        app(WorldStorage::class)->disk()->put($path, $bytes);

        // Like save.sh, it reports the world's server.properties as saved (#5377).
        return new ShellResult(0, 'mvmfile server.properties '.base64_encode(self::SAVED_PROPERTIES)."\n"
            .($level === null ? '' : "mvmlevel {$level}\n")
            .($mods === null ? '' : "mvmmods\n".implode('', array_map(fn (string $name, string $sha512): string => "mvmmod {$sha512} ".base64_encode($name)."\n", array_keys($mods), $mods)))
            .'size='.strlen($bytes).' sha256='.hash('sha256', $bytes)."\n");
    }

    /**
     * @param  array<string, string|false>  $changed
     */
    private function fakeWorldZip(array $changed): string
    {
        $file = tempnam(sys_get_temp_dir(), 'mvm-fake-save');
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('world/level.dat', 'saved by the fake VPS at '.now()->toIso8601String());
        $zip->addFromString('server.properties', self::SAVED_PROPERTIES);

        foreach ($changed as $name => $contents) {
            if ($contents === false) {
                $zip->deleteName($name);
            } elseif (str_ends_with($name, '/')) {
                $zip->addEmptyDir($name);
            } else {
                $zip->addFromString($name, $contents);
            }
        }

        $zip->close();
        $bytes = (string) file_get_contents($file);
        @unlink($file);

        return $bytes;
    }

    /**
     * @return array{commands: list<array{host: string, command: string}>, keys: list<string|null>, host_keys: list<string|null>, timeouts: list<int>, files: list<array{host: string, path: string, contents: string, mode: int}>, exit: int, output: string, unreachable: string|null, fail_matching: list<array{0: string, 1: int, 2: string}>, empty_world: bool, journal: string, mods: array<string, string>|null, level: string|null, pull: string|null, live: array<string, array<string, string|false>>, unit: array{active: string, sub: string, uptime: int, listening: bool, result: string, exit: string}}
     */
    private function state(): array
    {
        $state = $this->cache->get(self::KEY);
        $default = ['commands' => [], 'keys' => [], 'host_keys' => [], 'timeouts' => [], 'files' => [], 'exit' => 0, 'output' => '', 'unreachable' => null, 'fail_matching' => [], 'empty_world' => false, 'journal' => self::DONE, 'mods' => null, 'level' => null, 'pull' => null, 'live' => [], 'unit' => ['active' => 'active', 'sub' => 'running', 'uptime' => 3600, 'listening' => true, 'result' => 'success', 'exit' => '0']];

        /** @var array{commands: list<array{host: string, command: string}>, keys: list<string|null>, host_keys: list<string|null>, timeouts: list<int>, files: list<array{host: string, path: string, contents: string, mode: int}>, exit: int, output: string, unreachable: string|null, fail_matching: list<array{0: string, 1: int, 2: string}>, empty_world: bool, journal: string, mods: array<string, string>|null, level: string|null, pull: string|null, live: array<string, array<string, string|false>>, unit: array{active: string, sub: string, uptime: int, listening: bool, result: string, exit: string}} */
        return is_array($state) ? [...$default, ...$state] : $default;
    }
}
