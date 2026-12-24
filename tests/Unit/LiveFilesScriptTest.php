<?php

namespace Tests\Unit;

use App\Servers\LiveFiles;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * What the file manager runs on a running server's VPS (#6496), with a real sh in a temp folder.
 * It uses GNU find, stat and base64, as Ubuntu has them, so it's skipped elsewhere (CI runs it).
 */
class LiveFilesScriptTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('Needs GNU tools (CI runs it).');
        }

        $this->root = sys_get_temp_dir().'/mvm-live-'.bin2hex(random_bytes(4));

        foreach (['dir/world/region', 'dir/world/playerdata', 'dir/config', 'dir/plugins/Shop', 'outside'] as $folder) {
            mkdir("{$this->root}/{$folder}", 0777, true);
        }

        foreach (['dir/config/shop.yml' => "price: 1\n", 'dir/run.sh' => "#!/bin/sh\n", 'dir/world/level.dat' => 'level', 'dir/world/region/r.0.0.mca' => 'region',
            'dir/plugins/Shop/data.yml' => 'x', 'outside/keep.txt' => 'keep'] as $path => $contents) {
            file_put_contents("{$this->root}/{$path}", $contents);
        }

        chmod("{$this->root}/dir/run.sh", 0755);
        symlink("{$this->root}/outside", "{$this->root}/dir/plugins/out");
        symlink("{$this->root}/outside/keep.txt", "{$this->root}/dir/config/link.txt");
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($files as $file) {
                $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }

            rmdir($this->root);
        }

        parent::tearDown();
    }

    /**
     * @return array{0: int, 1: string} exit code, and what it answered (or why it refused)
     */
    private function script(string $what, string $path, int $bytes = 0, string $stdin = '', string $version = 'any', bool $raw = false): array
    {
        $process = proc_open(['sh', '-c', LiveFiles::SCRIPT, 'mvm-files', $what, "{$this->root}/dir", $path, (string) $bytes, $version],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($process);

        if ($raw) {
            return [$exit, $out];
        }

        return [$exit, preg_match('/^ok:(.*)$/m', $out, $m) === 1 ? (string) base64_decode($m[1], true) : trim($out.$err)];
    }

    private function put(string $path, string $contents, string $version = 'any'): array
    {
        return $this->script('put', $path, strlen($contents), $contents, $version);
    }

    private function contents(string $path): string
    {
        return (string) file_get_contents("{$this->root}/{$path}");
    }

    private function assertRefused(string $why, array $answer): void
    {
        $this->assertSame(LiveFiles::EXIT_REFUSED, $answer[0], $answer[1]);
        $this->assertStringContainsString($why, $answer[1]);
    }

    public function test_it_lists_a_folder(): void
    {
        [$exit, $out] = $this->script('list', '');
        $this->assertSame(0, $exit, $out);
        $names = array_map(fn (string $line): string => preg_replace('/^(\S) \d+ /', '$1 ', $line), array_filter(explode("\0", $out)));
        sort($names);
        $this->assertSame(['d config', 'd plugins', 'd world', 'f run.sh'], $names);
        $this->assertStringContainsString('f 9 shop.yml', $this->script('list', 'config')[1]);
        $this->assertMatchesRegularExpression('/^l \d+ out$/m', str_replace("\0", "\n", $this->script('list', 'plugins')[1]));
        $this->assertRefused('There is no folder nope', $this->script('list', 'nope'));
        $this->assertRefused('goes through a link', $this->script('list', 'plugins/out'));
    }

    public function test_it_reads_a_file_up_to_the_limit(): void
    {
        $this->assertSame([0, "price: 1\n"], $this->script('read', 'config/shop.yml', 9));
        $this->assertRefused('too big', $this->script('read', 'config/shop.yml', 8));
        $this->assertRefused('There is no file config/nope', $this->script('read', 'config/nope', 9));
        $this->assertRefused('There is no file config', $this->script('read', 'config', 9));
    }

    public function test_it_sends_any_file_as_it_is(): void
    {
        file_put_contents("{$this->root}/dir/plugins/shop.jar", "PK\0\xff\n");

        $this->assertSame([0, "ok:5\nPK\0\xff\n"], $this->script('get', 'plugins/shop.jar', 5, raw: true));
        $this->assertSame([0, "ok:5\nlevel"], $this->script('get', 'world/level.dat', 1 << 20, raw: true));
        $this->assertRefused('too big to download', $this->script('get', 'plugins/shop.jar', 4));
        $this->assertRefused('There is no file config', $this->script('get', 'config', 100));
        $this->assertRefused('There is no file nope', $this->script('get', 'nope', 100));
        $this->assertRefused('is a link', $this->script('get', 'config/link.txt', 100));
        $this->assertRefused('goes through a link', $this->script('get', 'plugins/out/keep.txt', 100));
    }

    public function test_it_writes_files_whole_and_keeps_their_mode(): void
    {
        $this->assertSame([0, ''], $this->put('run.sh', "#!/bin/sh\necho 'new'\n"));
        $this->assertSame("#!/bin/sh\necho 'new'\n", $this->contents('dir/run.sh'));
        $this->assertSame(0755, fileperms("{$this->root}/dir/run.sh") & 0777);

        $this->assertSame([0, ''], $this->put("plugins/Bob's shop \$(id).jar", "PK\0jar"));
        $this->assertSame("PK\0jar", $this->contents("dir/plugins/Bob's shop \$(id).jar"));
        $this->assertSame(0644, fileperms("{$this->root}/dir/plugins/Bob's shop \$(id).jar") & 0777);

        $this->assertSame([0, ''], $this->put('-rf', ''));
        $this->assertFileExists("{$this->root}/dir/-rf");

        // Cut short on the way: the old one stays, and nothing is left behind.
        $this->assertRefused('did not arrive whole', $this->script('put', 'config/shop.yml', 100, 'half'));
        $this->assertSame("price: 1\n", $this->contents('dir/config/shop.yml'));
        $this->assertRefused('is a folder', $this->put('config', 'x'));
        $this->assertRefused('There is no folder', $this->put('config/shop.yml/x', 'x'));
        $this->assertSame([], glob("{$this->root}/dir/{,*/}.mvm-*", GLOB_BRACE));
    }

    public function test_it_only_replaces_the_version_it_was_given(): void
    {
        $old = hash('sha256', "price: 1\n");
        $other = hash('sha256', 'something else');

        $this->assertSame([LiveFiles::EXIT_CONFLICT, "conflict:{$old}"], $this->put('config/shop.yml', 'mine', $other));
        $this->assertSame([LiveFiles::EXIT_CONFLICT, "conflict:{$old}"], $this->put('config/shop.yml', 'mine', 'none'));
        $this->assertSame([LiveFiles::EXIT_CONFLICT, 'conflict:none'], $this->put('config/gone.yml', 'mine', $old));
        $this->assertSame("price: 1\n", $this->contents('dir/config/shop.yml'));
        $this->assertFileDoesNotExist("{$this->root}/dir/config/gone.yml");
        $this->assertSame([], glob("{$this->root}/dir/{,*/}.mvm-*", GLOB_BRACE));

        $this->assertSame([0, ''], $this->put('config/shop.yml', 'mine', $old));
        $this->assertSame('mine', $this->contents('dir/config/shop.yml'));
        // Sent again: it's there already.
        $this->assertSame([0, ''], $this->put('config/shop.yml', 'mine', $old));
        $this->assertSame([0, ''], $this->put('config/new.yml', 'new', 'none'));
        $this->assertRefused('is a link', $this->put('config/link.txt', 'x', 'none'));
    }

    public function test_it_never_follows_a_link(): void
    {
        $this->assertRefused('is a link', $this->script('read', 'config/link.txt', 100));
        $this->assertRefused('is a link', $this->put('config/link.txt', 'x'));
        $this->assertRefused('is a link', $this->script('delete', 'config/link.txt'));
        $this->assertRefused('goes through a link', $this->script('read', 'plugins/out/keep.txt', 100));
        $this->assertRefused('goes through a link', $this->put('plugins/out/keep.txt', 'x'));
        $this->assertRefused('goes through a link', $this->script('folder', 'plugins/out/new'));
        $this->assertRefused('goes through a link', $this->script('delete', 'plugins/out/keep.txt'));

        // A folder with a link in it: the link goes, what it points at stays.
        $this->assertSame([0, ''], $this->script('delete', 'plugins'));
        $this->assertDirectoryDoesNotExist("{$this->root}/dir/plugins");
        $this->assertSame('keep', $this->contents('outside/keep.txt'));
        $this->assertSame(['keep.txt'], array_values(array_diff(scandir("{$this->root}/outside"), ['.', '..'])));
    }

    public function test_it_makes_folders_and_deletes(): void
    {
        $this->assertSame([0, ''], $this->script('folder', 'config/new one'));
        $this->assertDirectoryExists("{$this->root}/dir/config/new one");
        $this->assertRefused('already there', $this->script('folder', 'config/new one'));
        $this->assertSame([0, ''], $this->script('delete', 'config/new one'));
        $this->assertSame([0, ''], $this->script('delete', 'config/shop.yml'));
        $this->assertFileDoesNotExist("{$this->root}/dir/config/shop.yml");
        $this->assertRefused('There is no config/shop.yml', $this->script('delete', 'config/shop.yml'));
    }

    public function test_a_folder_with_world_files_is_not_deleted(): void
    {
        $this->assertRefused('Minecraft is using', $this->script('delete', 'world'));
        $this->assertRefused('Minecraft is using', $this->script('delete', 'world/region'));
        file_put_contents("{$this->root}/dir/world/playerdata/a.dat", 'x');
        $this->assertRefused('Minecraft is using', $this->script('delete', 'world/playerdata'));
        $this->assertSame('region', $this->contents('dir/world/region/r.0.0.mca'));
    }
}
