<?php

namespace Tests\Unit;

use App\Servers\WorldSync;
use PHPUnit\Framework\TestCase;

/**
 * prepare.sh's modpack steps (#5352), run for real with `sh` in a temp folder: which start
 * line mvm-launch.sh gets, and the memory flags in user_jvm_args.txt.
 */
class PackLaunchScriptTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $sh = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where sh 2>NUL' : 'command -v sh 2>/dev/null'));

        if ($sh === '') {
            $this->markTestSkipped('No sh here (CI runs it).');
        }

        $this->root = str_replace(DIRECTORY_SEPARATOR, '/', sys_get_temp_dir()).'/mvm-pack-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/m/work', 0777, true);
        mkdir($this->root.'/dir', 0777, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }

            rmdir($this->root);
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, string>  $files  path in the server folder => contents
     * @return array{0: int, 1: string}
     */
    private function runStep(string $step, array $files): array
    {
        foreach ($files as $path => $contents) {
            if (! is_dir(dirname("{$this->root}/dir/{$path}"))) {
                mkdir(dirname("{$this->root}/dir/{$path}"), 0777, true);
            }

            file_put_contents("{$this->root}/dir/{$path}", $contents);
        }

        $script = $this->root.'/step.sh';
        file_put_contents($script, "set -eu\nM='{$this->root}/m'\nDIR='{$this->root}/dir'\n".$step);

        $output = [];
        exec('sh '.escapeshellarg($script).' 2>&1', $output, $exit);

        return [$exit, implode("\n", $output)];
    }

    private function launchLine(): string
    {
        $launch = (string) file_get_contents($this->root.'/dir/mvm-launch.sh');
        $this->assertStringStartsWith("#!/bin/sh\n", $launch);

        // Line 1 is the shebang, line 2 the comment.
        return explode("\n", $launch)[2] ?? '';
    }

    public function test_a_neoforge_install_starts_from_its_unix_args_never_the_packs_restart_loop(): void
    {
        [$exit, $output] = $this->runStep(WorldSync::launchScript(), [
            'libraries/net/neoforged/neoforge/21.1.266/unix_args.txt' => '-p libraries/x.jar',
            'startserver.sh' => "while true; do java -jar x; done\n",
        ]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame('exec java @user_jvm_args.txt @libraries/net/neoforged/neoforge/21.1.266/unix_args.txt nogui "$@"', $this->launchLine());
        $this->assertStringContainsString('Starts with: java @user_jvm_args.txt @libraries/net/neoforged/neoforge/21.1.266/unix_args.txt nogui', $output);
    }

    public function test_forge_picks_the_newest_installed_version(): void
    {
        [$exit, $output] = $this->runStep(WorldSync::launchScript(), [
            'libraries/net/minecraftforge/forge/1.20.1-47.2.0/unix_args.txt' => 'old',
            'libraries/net/minecraftforge/forge/1.20.1-47.10.0/unix_args.txt' => 'new',
        ]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('@libraries/net/minecraftforge/forge/1.20.1-47.10.0/unix_args.txt', $this->launchLine());
    }

    public function test_fabric_quilt_and_plain_jars_are_found_in_that_order(): void
    {
        [$exit] = $this->runStep(WorldSync::launchScript(), ['quilt-server-launch.jar' => 'q', 'server.jar' => 's']);
        $this->assertSame(0, $exit);
        $this->assertSame('exec java @user_jvm_args.txt -jar quilt-server-launch.jar nogui "$@"', $this->launchLine());

        [$exit] = $this->runStep(WorldSync::launchScript(), ['fabric-server-launch.jar' => 'f']);
        $this->assertSame(0, $exit);
        $this->assertSame('exec java @user_jvm_args.txt -jar fabric-server-launch.jar nogui "$@"', $this->launchLine());
    }

    public function test_a_pack_with_nothing_to_start_fails_with_a_reason(): void
    {
        [$exit, $output] = $this->runStep(WorldSync::launchScript(), ['mods/a.jar' => 'a', 'startserver.sh' => 'x']);

        $this->assertSame(26, $exit);
        $this->assertStringContainsString("Couldn't find how to start this pack", $output);
        $this->assertFileDoesNotExist($this->root.'/dir/mvm-launch.sh');
    }

    /**
     * packLoaderScript() with dl/get and java stubbed: dl serves a fixed .sha256, get logs its
     * arguments, java logs its own and writes the unix_args.txt a real installer would.
     *
     * @param  array<string, string>  $files
     * @return array{0: int, 1: string}
     */
    private function runLoaderStep(array $files, string $sha256File = "ABCDEF0123456789abcdef0123456789ABCDEF0123456789abcdef0123456789  neoforge.jar\n"): array
    {
        mkdir($this->root.'/bin');
        file_put_contents($this->root.'/sha256', $sha256File);
        file_put_contents($this->root.'/bin/java', "#!/bin/sh\necho \"java \$* in \$(basename \"\$PWD\")\"\nmkdir -p libraries/net/neoforged/neoforge/x\necho args > libraries/net/neoforged/neoforge/x/unix_args.txt\n");
        // Not root here: runuser says who it would be, and nothing of this machine is ended.
        file_put_contents($this->root.'/bin/runuser', "#!/bin/sh\necho \"runuser \$1 \$2\"\nshift 3\nexec \"\$@\"\n");
        file_put_contents($this->root.'/bin/chown', "#!/bin/sh\necho \"chown \$1 \$2\"\n");
        file_put_contents($this->root.'/bin/pkill', "#!/bin/sh\necho \"pkill \$*\"\n");

        foreach (['java', 'runuser', 'chown', 'pkill'] as $tool) {
            chmod("{$this->root}/bin/{$tool}", 0755);
        }

        $stubs = "PATH='{$this->root}/bin':\$PATH\n"
            ."dl() { echo \"dl \$1\"; cp '{$this->root}/sha256' \"\$2\"; }\n"
            ."get() { echo \"get \$1 \$2 \$3 \$4\"; echo jar > \"\$2\"; }\n";

        return $this->runStep($stubs.WorldSync::installerFunction().WorldSync::packLoaderScript(), $files);
    }

    public function test_a_pack_whose_start_script_downloads_neoforge_gets_that_version_installed(): void
    {
        // All the Mods 10 To the Sky's run.sh, cut down; Windows line endings.
        $runSh = "#!/bin/sh\r\nset -eu\r\nNEOFORGE_VERSION=21.1.250\r\nINSTALLER=\"neoforge-\$NEOFORGE_VERSION-installer.jar\"\r\nwhile true; do java @user_jvm_args.txt nogui; done\r\n";

        [$exit, $output] = $this->runLoaderStep(['run.sh' => $runSh, 'mods/a.jar' => 'a']);

        $this->assertSame(0, $exit, $output);
        $url = 'https://maven.neoforged.net/releases/net/neoforged/neoforge/21.1.250/neoforge-21.1.250-installer.jar';
        $this->assertStringContainsString('its start script names NeoForge 21.1.250', $output);
        $this->assertStringContainsString("dl {$url}.sha256", $output);
        $this->assertStringContainsString("get {$url} {$this->root}/m/work/loader-installer.jar sha256 abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789", $output);
        $this->assertStringContainsString('Running the NeoForge 21.1.250 installer', $output);
        // As the minecraft user (#7193), who gets the folder first and can't read /root/.mvm.
        $this->assertMatchesRegularExpression('~chown -R minecraft:minecraft\nrunuser -u minecraft\njava -jar /tmp/mvm-installer\.\w+/installer\.jar --installServer in dir\npkill -KILL -u minecraft~', $output);
        $this->assertFileExists($this->root.'/dir/libraries/net/neoforged/neoforge/x/unix_args.txt');
    }

    public function test_forge_versions_get_the_minecraft_version_and_variables_txt_is_read(): void
    {
        [$exit, $output] = $this->runLoaderStep(['startserver.sh' => "export MINECRAFT_VERSION='1.20.1'\nexport FORGE_VERSION=\"47.3.0\"\n"]);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('get https://maven.minecraftforge.net/net/minecraftforge/forge/1.20.1-47.3.0/forge-1.20.1-47.3.0-installer.jar ', $output);

        $this->tearDown();
        $this->setUp();

        [$exit, $output] = $this->runLoaderStep(['variables.txt' => "MINECRAFT_VERSION=1.21.1\nMODLOADER=NeoForge\nMODLOADER_VERSION=21.1.266\n"]);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('names NeoForge 21.1.266', $output);
    }

    public function test_the_admins_run_sh_from_the_server_page_counts_too(): void
    {
        mkdir($this->root.'/m/files');
        file_put_contents($this->root.'/m/files/run.sh', "NEOFORGE_VERSION=21.1.250\n");

        [$exit, $output] = $this->runLoaderStep(['mods/a.jar' => 'a']);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('names NeoForge 21.1.250', $output);
    }

    public function test_a_shipped_installer_only_names_the_version_and_an_installed_pack_is_left_alone(): void
    {
        // #7193: the jar in the pack is never run; the same version comes from the loader's site.
        [$exit, $output] = $this->runLoaderStep(['neoforge-21.1.266-installer.jar' => 'x', 'run.sh' => "NEOFORGE_VERSION=21.1.250\n"]);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('ships an installer for NeoForge 21.1.266', $output);
        $this->assertStringContainsString("get https://maven.neoforged.net/releases/net/neoforged/neoforge/21.1.266/neoforge-21.1.266-installer.jar {$this->root}/m/work/loader-installer.jar sha256 ", $output);
        $this->assertStringNotContainsString("java -jar {$this->root}/dir", $output);

        $this->tearDown();
        $this->setUp();

        [$exit, $output] = $this->runLoaderStep(['forge-1.20.1-47.4.0-installer.jar' => 'x']);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('get https://maven.minecraftforge.net/net/minecraftforge/forge/1.20.1-47.4.0/forge-1.20.1-47.4.0-installer.jar ', $output);

        $this->tearDown();
        $this->setUp();

        [$exit, $output] = $this->runLoaderStep(['libraries/x.jar' => 'x', 'run.sh' => "NEOFORGE_VERSION=21.1.250\n"]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame('', $output);
    }

    public function test_an_installer_without_a_readable_version_stops_the_install(): void
    {
        foreach (['forge-latest-installer.jar', 'neoforge-21.1 $(id)-installer.jar', 'forge-installer-installer.jar'] as $jar) {
            [$exit, $output] = $this->runLoaderStep([$jar => 'x']);
            $this->assertSame(25, $exit, $output);
            $this->assertStringContainsString("Can't read the loader's version from the pack's {$jar}", $output);
            $this->assertStringNotContainsString('java', $output);

            $this->tearDown();
            $this->setUp();
        }
    }

    public function test_links_an_installer_leaves_are_gone_before_root_writes_again_and_its_failure_counts(): void
    {
        $this->runLoaderStep([]);
        file_put_contents($this->root.'/outside', 'untouched');
        $path = "PATH='{$this->root}/bin':\$PATH\n";
        $call = 'if run_installer "$M/work/x.jar" --installServer; then echo worked; else echo refused; fi'."\n";
        file_put_contents($this->root.'/m/work/x.jar', 'jar');

        file_put_contents($this->root.'/bin/java', "#!/bin/sh\nln -s '{$this->root}/outside' mvm-launch.sh\n");
        [$exit, $output] = $this->runStep($path.WorldSync::installerFunction().$call.WorldSync::launchScript(), ['server.jar' => 's']);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('worked', $output);
        $this->assertSame('untouched', file_get_contents($this->root.'/outside'));
        $this->assertFalse(is_link($this->root.'/dir/mvm-launch.sh'));

        file_put_contents($this->root.'/bin/java', "#!/bin/sh\nexit 1\n");
        [, $output] = $this->runStep($path.WorldSync::installerFunction().$call, []);
        $this->assertStringContainsString('refused', $output);
        $this->assertSame([], glob('/tmp/mvm-installer.*/installer.jar') ?: []);
    }

    public function test_odd_versions_are_ignored_and_a_bad_hash_file_stops_the_install(): void
    {
        // A version that isn't a plain word (here from a variable) and Forge without Minecraft: nothing to download.
        [$exit, $output] = $this->runLoaderStep(['run.sh' => "NEOFORGE_VERSION=\$(curl evil)\nFORGE_VERSION=47.3.0\n"]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame('', $output);

        $this->tearDown();
        $this->setUp();

        [$exit, $output] = $this->runLoaderStep(['run.sh' => "NEOFORGE_VERSION=21.1.250\n"], "<html>Not found</html>\n");
        $this->assertSame(23, $exit, $output);
        $this->assertStringContainsString("isn't a SHA-256", $output);
        $this->assertStringNotContainsString('get ', $output);
    }

    public function test_the_memory_flags_replace_the_packs_own_and_warn_when_it_wants_more(): void
    {
        $atm10 = "# Xmx and Xms set the maximum and minimum RAM usage.\n-Xms4G\n-Xmx8G\n-XX:+UseG1GC\n-XX:MaxGCPauseMillis=200\n";

        [$exit, $output] = $this->runStep(WorldSync::heapScript(6400), ['user_jvm_args.txt' => $atm10]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame(
            "# Xmx and Xms set the maximum and minimum RAM usage.\n-XX:+UseG1GC\n-XX:MaxGCPauseMillis=200\n-Xms6400M\n-Xmx6400M\n",
            file_get_contents($this->root.'/dir/user_jvm_args.txt'),
        );
        $this->assertStringContainsString('The pack asks for -Xmx8G, but this server type leaves Java 6400 MB', $output);
        $this->assertStringContainsString('Java memory: 6400 MB (from the server type).', $output);
    }

    public function test_enough_memory_gives_no_warning_and_a_missing_file_is_made(): void
    {
        [$exit, $output] = $this->runStep(WorldSync::heapScript(13056), ['user_jvm_args.txt' => "-Xmx8192M\n"]);
        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString('asks for', $output);
        $this->assertSame("-Xms13056M\n-Xmx13056M\n", file_get_contents($this->root.'/dir/user_jvm_args.txt'));

        unlink($this->root.'/dir/user_jvm_args.txt');
        [$exit] = $this->runStep(WorldSync::heapScript(1024), []);
        $this->assertSame(0, $exit);
        $this->assertSame("-Xms1024M\n-Xmx1024M\n", file_get_contents($this->root.'/dir/user_jvm_args.txt'));
    }
}
