<?php

namespace Tests\Unit;

use App\Minecraft\Download;
use App\Minecraft\InstallPlan;
use App\Minecraft\Packs\PackPlan;
use App\Minecraft\Software;
use App\Models\Server;
use App\Models\WorldArchive;
use App\Servers\ServerFiles;
use App\Servers\WorldSync;
use App\WorldStorage\StorageSettings;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * A version update's steps in prepare.sh and the mod list in save.sh (#6115), cut out of the
 * real scripts and run with `sh` in a temp folder. curl, java and iptables are stand-ins.
 */
class UpdateScriptTest extends TestCase
{
    private const HOST_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGZha2Utd29ybGQtc3RvcmFnZS1ob3N0LWtleQ==';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Needs a Unix sh (CI runs it).');
        }

        $this->root = sys_get_temp_dir().'/mvm-update-'.bin2hex(random_bytes(4));

        foreach (['m/work', 'dir/world', 'dir/plugins', 'dir/mods', 'bin'] as $folder) {
            mkdir("{$this->root}/{$folder}", 0777, true);
        }

        // curl writes "new jar" to whatever follows -o.
        $this->bin('curl', 'while [ $# -gt 0 ]; do if [ "$1" = -o ]; then printf "new jar" > "$2"; fi; shift; done');
        $this->bin('java', 'echo "java $*"; for a in "$@"; do last=$a; done; printf launcher > "$last/fabric-server-launch.jar"');
        file_put_contents("{$this->root}/dir/server.jar", 'old jar');
        file_put_contents("{$this->root}/dir/world/level.dat", 'the world');
        file_put_contents("{$this->root}/dir/server.properties", "motd=mine\n");
        file_put_contents("{$this->root}/dir/plugins/shop.jar", 'a plugin');
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }

            rmdir($this->root);
        }

        parent::tearDown();
    }

    private function bin(string $name, string $body): void
    {
        file_put_contents("{$this->root}/bin/{$name}", "#!/bin/sh\n{$body}\n");
        chmod("{$this->root}/bin/{$name}", 0755);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runPart(string $script, string $from, string $to): array
    {
        $start = strpos($script, $from);
        $this->assertNotFalse($start, "No \"{$from}\" in the script.");
        $end = strpos($script, $to, $start);
        $this->assertNotFalse($end, "No \"{$to}\" after it.");

        $file = "{$this->root}/step.sh";
        file_put_contents($file, "set -eu\nPATH='{$this->root}/bin':\"\$PATH\"\nM='{$this->root}/m'\nDIR='{$this->root}/dir'\n".substr($script, $start, $end - $start));
        exec('sh '.escapeshellarg($file).' 2>&1', $output, $exit);

        return [$exit, implode("\n", $output)];
    }

    private function server(Software $software): Server
    {
        $server = new Server;
        $server->slug = 'survival';
        $server->software = $software;

        return $server;
    }

    private function storage(): StorageSettings
    {
        return new StorageSettings(driver: 'sftp', host: 'storage.example.com', port: 22, username: 'u', password: 'p', privateKey: null, root: 'worlds', ftps: true, hostKey: self::HOST_KEY);
    }

    private function prepare(Software $software, ?InstallPlan $plan, bool $upgrade = true, bool $closed = false): string
    {
        $archive = new WorldArchive;
        $archive->path = 'survival/20261222-180000-abcdef-save.zip';
        $archive->size = 9;
        $archive->sha256 = str_repeat('c', 64);

        return WorldSync::prepareFiles($this->server($software), $archive, $this->storage(), null, $plan, $upgrade, $closed)['/root/.mvm/prepare.sh'][0];
    }

    private function jar(string $sha1): Download
    {
        return new Download('https://piston-data.mojang.com/v1/objects/x/server.jar', 'server.jar', 'sha1', $sha1);
    }

    public function test_only_the_server_jar_changes(): void
    {
        $script = $this->prepare(Software::Vanilla, new InstallPlan(Software::Vanilla, '26.3', 'Vanilla 26.3', [$this->jar(sha1('new jar'))]));

        [$exit, $output] = $this->runPart($script, '# Update the saved world', '# No symbolic links');

        $this->assertSame([0, 'Updating to Vanilla 26.3'], [$exit, $output]);
        $this->assertStringEqualsFile("{$this->root}/dir/server.jar", 'new jar');
        $this->assertStringEqualsFile("{$this->root}/dir/world/level.dat", 'the world');
        $this->assertStringEqualsFile("{$this->root}/dir/server.properties", "motd=mine\n");
        $this->assertStringEqualsFile("{$this->root}/dir/plugins/shop.jar", 'a plugin');
    }

    public function test_a_jar_with_the_wrong_hash_stops_the_update(): void
    {
        $script = $this->prepare(Software::Vanilla, new InstallPlan(Software::Vanilla, '26.3', 'Vanilla 26.3', [$this->jar(str_repeat('0', 40))]));

        [$exit, $output] = $this->runPart($script, '# Update the saved world', '# No symbolic links');

        $this->assertSame(24, $exit);
        $this->assertStringContainsString("server.jar doesn't match the sha1", $output);
    }

    public function test_fabric_gets_a_new_launcher_and_keeps_its_mods(): void
    {
        file_put_contents("{$this->root}/dir/fabric-server-launch.jar", 'old launcher');
        file_put_contents("{$this->root}/dir/mods/lithium.jar", 'a mod');
        $this->bin('runuser', 'echo "as $2"; shift 3; exec "$@"');
        $this->bin('chown', 'echo "chown $*"');
        $this->bin('pkill', 'echo "pkill $*"');
        $installer = new Download('https://maven.fabricmc.net/x/fabric-installer.jar', 'fabric-installer.jar', 'sha256', hash('sha256', 'new jar'), intoServerFolder: false);
        $script = $this->prepare(Software::Fabric, new InstallPlan(Software::Fabric, '26.3', 'Fabric 26.3', [$this->jar(sha1('new jar')), $installer], fabricLoader: '0.20.1'));

        [$exit, $output] = $this->runPart($script, '# Update the saved world', '# No symbolic links');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('server -mcversion 26.3 -loader 0.20.1 -dir', $output);
        $this->assertStringContainsString('as minecraft', $output);
        $this->assertStringEqualsFile("{$this->root}/dir/fabric-server-launch.jar", 'launcher');
        $this->assertStringEqualsFile("{$this->root}/dir/mods/lithium.jar", 'a mod');
    }

    public function test_the_port_is_closed_before_the_start_or_it_doesnt_start(): void
    {
        $plan = new InstallPlan(Software::Vanilla, '26.3', 'Vanilla 26.3', [$this->jar(str_repeat('0', 40))]);
        $script = $this->prepare(Software::Vanilla, $plan, closed: true);
        $this->bin('iptables', 'echo "iptables $*"');
        $this->bin('ip6tables', 'echo "ip6tables $*"');

        [$exit, $output] = $this->runPart($script, 'PORT=25565', 'systemctl start "$UNIT"');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('iptables -I INPUT -p tcp --dport 25565 ! -i lo -j DROP', $output);

        $this->bin('iptables', 'exit 1');
        [$exit, $output] = $this->runPart($script, 'PORT=25565', 'systemctl start "$UNIT"');
        $this->assertSame(28, $exit);
        $this->assertStringContainsString('not starting it', $output);

        $this->assertStringNotContainsString('shut iptables', $this->prepare(Software::Vanilla, $plan));
    }

    public function test_a_saved_world_is_only_installed_over_for_an_update(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->prepare(Software::Vanilla, new InstallPlan(Software::Vanilla, '26.3', 'Vanilla 26.3', [$this->jar(str_repeat('0', 40))]), upgrade: false);
    }

    public function test_a_save_only_starts_once_nothing_of_the_minecraft_user_runs(): void
    {
        $script = WorldSync::saveFiles($this->server(Software::Vanilla), $this->storage())['/root/.mvm/save.sh'][0];
        $this->bin('runuser', 'echo "as $2: $4"');
        $this->bin('find', ':');
        $this->bin('sleep', 'echo "sleep $1"');
        // Two tries find something to end, the third finds nothing (pkill says 1).
        $this->bin('pkill', "echo \"pkill \$*\"; echo x >> '{$this->root}/tries'; [ \"\$(wc -l < '{$this->root}/tries')\" -lt 3 ]");

        [$exit, $output] = $this->runPart($script, '# Nothing of the minecraft user', 'drop_windows_names() {');
        $this->assertSame([0, "pkill -KILL -u minecraft\nsleep 1\npkill -KILL -u minecraft\nsleep 1\npkill -KILL -u minecraft\nas minecraft: chmod"], [$exit, $output]);

        // One that won't go, or a pkill that fails (3): no save, so the VPS stays.
        foreach (['exit 0', 'exit 3'] as $pkill) {
            $this->bin('pkill', $pkill);
            [$exit, $output] = $this->runPart($script, '# Nothing of the minecraft user', 'drop_windows_names() {');
            $this->assertSame(36, $exit);
            $this->assertStringContainsString('still running: not saving the world meanwhile.', $output);
            $this->assertStringNotContainsString('as minecraft', $output);
        }
    }

    public function test_the_rule_for_the_clouds_own_data_is_added_once_and_never_stops_a_start(): void
    {
        $script = $this->prepare(Software::Vanilla, new InstallPlan(Software::Vanilla, '26.3', 'Vanilla 26.3', [$this->jar(str_repeat('0', 40))]));
        $rule = 'OUTPUT -d 169.254.169.254 -m owner --uid-owner minecraft -j REJECT';
        $part = fn (): array => $this->runPart($script, "# The cloud's own data", 'check_zip() {');

        $this->bin('iptables', 'echo "iptables $*"; [ "$1" = -I ]');
        $this->assertSame([0, "iptables -I {$rule}"], $part());

        $this->bin('iptables', 'echo "iptables $*"; [ "$1" = -C ]');
        $this->assertSame([0, ''], $part(), "It's there already.");

        $this->bin('iptables', 'exit 1');
        [$exit, $output] = $part();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString("Couldn't add the firewall rule", $output);
    }

    public function test_the_firewall_opens_ssh_for_the_app_only_and_a_failure_starts_without_it(): void
    {
        $script = $this->prepare(Software::Vanilla, new InstallPlan(Software::Vanilla, '26.3', 'Vanilla 26.3', [$this->jar(str_repeat('0', 40))]));
        $off = "{$this->root}/firewall-off";
        $script = str_replace("OFF='/root/.mvm/firewall-off'", "OFF='{$off}'", $script);
        $run = fn (string $ssh): array => $this->runPart(str_replace('# The firewall (#7212)', "SSH_CONNECTION='{$ssh}'\n# The firewall (#7212)", $script), "SSH_CONNECTION='", 'systemctl start "$UNIT"');
        $this->bin('ufw', "echo \"\$*\" >> '{$this->root}/calls'");
        $this->bin('systemctl', ':');
        $this->bin('systemd-run', "echo undo >> '{$this->root}/calls'");

        $this->assertSame([0, 'The firewall is on. Open to everyone: 25565/tcp.'], $run('203.0.113.7 50000 198.51.100.1 22'));
        $this->assertSame([
            '--force reset', 'default deny incoming', 'default allow outgoing',
            'allow proto tcp from 203.0.113.7 to any port 22', 'allow 25565/tcp', 'undo', '--force enable',
        ], file("{$this->root}/calls", FILE_IGNORE_NEW_LINES));
        $this->assertFileDoesNotExist($off);

        // No timer to undo it, or no address to let in: it's off, and stays off on the next try.
        foreach (['203.0.113.7 50000 198.51.100.1 22' => 'exit 1', '' => ':'] as $ssh => $timer) {
            file_put_contents("{$this->root}/calls", '');
            $this->bin('systemd-run', $timer);
            [$exit, $output] = $run($ssh);
            $this->assertSame(0, $exit);
            $this->assertStringContainsString('starting without it', $output);
            $calls = file("{$this->root}/calls", FILE_IGNORE_NEW_LINES);
            $this->assertNotContains('--force enable', $calls);
            $this->assertSame('--force disable', end($calls));
            $this->assertFileExists($off);
            $this->assertStringContainsString('stays off', $run($ssh)[1]);
            unlink($off);
        }
    }

    public function test_a_world_that_leaves_paper_gets_vanillas_folders(): void
    {
        $dir = "{$this->root}/dir";
        file_put_contents("{$dir}/server.properties", "level-name=my world\r\nmotd=mine\n");
        $overworld = 'my world/dimensions/minecraft/overworld/data/minecraft';

        foreach (['my world_nether/DIM-1/region', 'my world_the_end/DIM1/region', $overworld] as $folder) {
            mkdir("{$dir}/{$folder}", 0777, true);
        }

        file_put_contents("{$dir}/my world_nether/DIM-1/region/r.0.0.mca", 'nether');
        file_put_contents("{$dir}/my world_the_end/DIM1/region/r.0.0.mca", 'end');
        file_put_contents("{$dir}/{$overworld}/world_gen_settings.dat", 'seed');
        file_put_contents("{$dir}/{$overworld}/raids.dat", 'raids');
        $plan = new InstallPlan(Software::Vanilla, '26.3', 'Vanilla 26.3', [$this->jar(sha1('new jar'))]);
        $script = $this->prepare(Software::Paper, $plan);

        [$exit, $output] = $this->runPart($script, "# Paper's world folders", '# No symbolic links');

        $this->assertSame(0, $exit, $output);
        $this->assertStringEqualsFile("{$dir}/my world/DIM-1/region/r.0.0.mca", 'nether');
        $this->assertStringEqualsFile("{$dir}/my world/DIM1/region/r.0.0.mca", 'end');
        $this->assertStringEqualsFile("{$dir}/my world/data/minecraft/world_gen_settings.dat", 'seed');
        $this->assertStringEqualsFile("{$dir}/{$overworld}/raids.dat", 'raids');

        // A folder that's there already is never written over.
        mkdir("{$dir}/my world_nether/DIM-1", 0777, true);
        [$exit, $output] = $this->runPart($script, "# Paper's world folders", '# No symbolic links');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Left my world_nether where it is', $output);
        $this->assertStringEqualsFile("{$dir}/my world/DIM-1/region/r.0.0.mca", 'nether');

        $this->assertStringNotContainsString("Paper's world folders", $this->prepare(Software::Vanilla, $plan));
        $paper = new InstallPlan(Software::Paper, '26.3', 'Paper 26.3', [$this->jar(sha1('new jar'))]);
        $this->assertStringNotContainsString("Paper's world folders", $this->prepare(Software::Paper, $paper));
    }

    public function test_a_save_reports_the_worlds_level_dat(): void
    {
        $this->bin('base64', 'openssl base64 -A -in "$3"');
        $this->bin('stat', 'wc -c < "$3" | tr -d " "');
        $script = WorldSync::saveFiles($this->server(Software::Vanilla), $this->storage())['/root/.mvm/save.sh'][0];

        [$exit, $output] = $this->runPart($script, 'MAX_LEVEL=', 'echo "size=');
        $this->assertSame([0, 'mvmlevel '.base64_encode('the world')], [$exit, $output]);

        // No properties file, no world, or one too big: nothing, and the save goes on.
        unlink("{$this->root}/dir/server.properties");
        file_put_contents("{$this->root}/dir/world/level.dat", str_repeat('x', 262145));
        $this->assertSame([0, ''], $this->runPart($script, 'MAX_LEVEL=', 'echo "size='));
        unlink("{$this->root}/dir/world/level.dat");
        $this->assertSame([0, ''], $this->runPart($script, 'MAX_LEVEL=', 'echo "size='));

        $this->assertStringNotContainsString('mvmlevel', WorldSync::saveFiles($this->server(Software::Custom), $this->storage())['/root/.mvm/save.sh'][0]);
    }

    /**
     * A modpack update (#7095): the steps around the pack's install, which is a stand-in here.
     *
     * @return array{0: int, 1: string}
     */
    private function updatePack(string $install): array
    {
        $archive = new WorldArchive;
        $archive->path = 'survival/20261222-180000-abcdef-save.zip';
        $archive->size = 9;
        $archive->sha256 = str_repeat('c', 64);
        $script = WorldSync::prepareFiles($this->server(Software::PackUrl), $archive, $this->storage(), null, PackPlan::forUrl('https://example.com/new.zip'), upgrade: true)['/root/.mvm/prepare.sh'][0];
        $start = (int) strpos($script, '# The saved folder goes aside');
        $installs = (int) strpos($script, '# Install Server pack from example.com');
        $carry = (int) strpos($script, "# The world and the server's own files");
        $end = (int) strpos($script, '# No symbolic links');
        $this->assertTrue($start > 0 && $start < $installs && $installs < $carry && $carry < $end);

        return $this->runPart(substr($script, $start, $installs - $start)."\n{$install}\n".substr($script, $carry, $end - $carry).'#end', '# The saved', '#end');
    }

    public function test_a_modpack_update_brings_over_only_the_world_and_the_servers_own_files(): void
    {
        $dir = "{$this->root}/dir";
        file_put_contents("{$dir}/server.properties", "level-name=my world\r\nmotd=mine\n");
        $this->files(['my world/level.dat', 'my world/region/r.0.0.mca', 'my world_nether/DIM-1/r.mca', 'mods/old.jar', 'config/old.toml', 'libraries/net/neoforged/neoforge/1/unix_args.txt', 'whitelist.json', 'banned-ips.json', 'mvm-launch.sh']);
        file_put_contents("{$dir}/world/level.dat", 'another world');
        symlink('/etc/passwd', "{$dir}/my world/link");

        // The new pack ships its own settings and a world of the same name.
        [$exit, $output] = $this->updatePack('mkdir -p "$DIR/mods" "$DIR/config" "$DIR/my world/region"; echo new > "$DIR/mods/new.jar"; echo new > "$DIR/config/new.toml"; echo pack > "$DIR/server.properties"; echo pack > "$DIR/my world/region/r.9.9.mca"');

        $this->assertSame(0, $exit, $output);
        exec('cd '.escapeshellarg($dir).' && find . -type f -o -type l | sort', $found);
        $this->assertSame(['./banned-ips.json', './config/new.toml', './mods/new.jar', './my world/level.dat', './my world/region/r.0.0.mca', './my world_nether/DIM-1/r.mca', './server.properties', './whitelist.json', './world/level.dat'], $found);
        $this->assertStringEqualsFile("{$dir}/server.properties", "level-name=my world\r\nmotd=mine\n");
        $this->assertStringContainsString('Brought over my world.', $output);
        $this->assertDirectoryDoesNotExist("{$this->root}/m/work/old");
    }

    public function test_a_modpack_update_opens_the_saved_world_whatever_the_new_pack_calls_its_own(): void
    {
        unlink("{$this->root}/dir/server.properties");

        [$exit, $output] = $this->updatePack('printf "motd=pack\nlevel-name=skyblock\n" > "$DIR/server.properties"');

        $this->assertSame(0, $exit, $output);
        $this->assertStringEqualsFile("{$this->root}/dir/server.properties", "motd=pack\nlevel-name=world\n");
        $this->assertStringEqualsFile("{$this->root}/dir/world/level.dat", 'the world');
    }

    public function test_a_modpack_update_without_a_world_to_bring_over_installs_nothing(): void
    {
        file_put_contents("{$this->root}/dir/server.properties", "level-name=elsewhere\n");
        [$exit, $output] = $this->updatePack('echo installing');
        $this->assertSame(35, $exit);
        $this->assertStringContainsString('has no world in elsewhere', $output);
        $this->assertStringNotContainsString('installing', $output);
    }

    public function test_a_modpack_update_refuses_a_world_that_is_the_server_folder(): void
    {
        file_put_contents("{$this->root}/dir/server.properties", "level-name=./\n");
        $this->files(['level.dat']);
        [$exit, $output] = $this->updatePack('echo installing');
        $this->assertSame(35, $exit, $output);
    }

    public function test_folders_named_after_a_windows_path_never_get_into_a_save_or_out_of_one(): void
    {
        $dir = "{$this->root}/dir";
        $this->files(['C:\\Users\\PC\\Downloads/pack.txt', 'D:data/x', 'config/a\\b.toml', 'config/keep.toml', 'config/C:keep']);
        $save = WorldSync::saveFiles($this->server(Software::Modrinth), $this->storage())['/root/.mvm/save.sh'][0];

        [$exit, $output] = $this->runPart($save, 'drop_windows_names() {', '# Zipped as the minecraft user');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Left out C:\\Users\\PC\\Downloads: a mod made it from a Windows path.', $output);
        $this->assertSame(['.', '..', 'config', 'mods', 'plugins', 'server.jar', 'server.properties', 'world'], scandir($dir));
        $this->assertSame(['.', '..', 'C:keep', 'keep.toml'], scandir("{$dir}/config"));

        // A save from before this fix opens too; an uploaded zip still has to follow every rule.
        $archive = new WorldArchive;
        $archive->path = 'survival/20261222-180000-abcdef-save.zip';
        $archive->size = 9;
        $archive->sha256 = str_repeat('c', 64);

        foreach (['save' => true, 'upload' => false, 'import' => false] as $source => $own) {
            $archive->source = $source;
            $script = WorldSync::prepareFiles($this->server(Software::Modrinth), $archive, $this->storage())['/root/.mvm/prepare.sh'][0];
            $this->assertSame($own, str_contains($script, 'check_zip "$M/work/world.zip" "The saved world" own'), $source);
            $this->assertSame($own, str_contains($script, 'drop_windows_names "$M/work/unpack"'), $source);
        }
    }

    public function test_the_apps_own_saves_may_hold_odd_names_but_nothing_outside_the_folder(): void
    {
        $script = $this->prepare(Software::Vanilla, new InstallPlan(Software::Vanilla, '26.3', 'Vanilla 26.3', [$this->jar(sha1('new jar'))]));
        $this->bin('unzip', 'exit 0');
        $check = function (string $name, string $own) use ($script): int {
            $this->bin('zipinfo', 'if [ "$1" = -1 ]; then printf "%s\n" '.escapeshellarg($name).'; else echo "-rw-r--r--"; fi');
            $functions = substr($script, (int) strpos($script, 'check_zip() {'), (int) strpos($script, '# check_tar') - (int) strpos($script, 'check_zip() {'));

            return $this->runPart("{$functions}\ncheck_zip a.zip World {$own}\n#end", 'check_zip() {', '#end')[0];
        };

        $this->assertSame([0, 27], [$check('C:\\Users\\PC/', 'own'), $check('C:\\Users\\PC/', '')]);
        $this->assertSame([27, 27], [$check('../up.txt', 'own'), $check('../up.txt', '')]);
        $this->assertSame([27, 27], [$check('/etc/x', 'own'), $check('/etc/x', '')]);
        $this->assertSame([0, 0], [$check('world/level.dat', 'own'), $check('world/level.dat', '')]);
    }

    public function test_a_fabric_save_lists_its_mods(): void
    {
        file_put_contents("{$this->root}/dir/mods/Bob's mod 1.0.jar", 'one');
        file_put_contents("{$this->root}/dir/mods/notes.txt", 'not a mod');
        $script = WorldSync::saveFiles($this->server(Software::Fabric), $this->storage())['/root/.mvm/save.sh'][0];
        // GNU's `base64 -w 0` isn't on every macOS.
        $this->bin('base64', 'openssl base64 -A');

        [$exit, $output] = $this->runPart($script, 'echo mvmmods', 'echo "size=');

        $this->assertSame(0, $exit, $output);
        $this->assertSame([['name' => "Bob's mod 1.0.jar", 'sha512' => hash('sha512', 'one')]], ServerFiles::modsFromSaveOutput($output));

        // No list asked for is not the same as no mods.
        $this->assertNull(ServerFiles::modsFromSaveOutput("size=1\n"));
        $this->assertSame([], ServerFiles::modsFromSaveOutput("mvmmods\nsize=1\n"));
        $this->assertStringNotContainsString('mvmmods', WorldSync::saveFiles($this->server(Software::Paper), $this->storage())['/root/.mvm/save.sh'][0]);
    }

    /**
     * A server jar as Mojang and Paper make them: lists of what it unpacks (#6555).
     *
     * @param  list<string>  $libraries
     */
    private function bundler(string $path, string $version, array $libraries, ?string $mojang = null): void
    {
        $zip = new \ZipArchive;
        $zip->open("{$this->root}/dir/{$path}", \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        // Real lists end without a line break.
        $zip->addFromString('META-INF/versions.list', "aa\t{$version}\t{$version}");
        $zip->addFromString('META-INF/libraries.list', implode("\n", array_map(fn (string $file): string => "bb\tname\t{$file}", $libraries)));

        if ($mojang !== null) {
            $zip->addFromString('META-INF/download-context', "cc\thttps://piston-data.mojang.com/server.jar\t{$mojang}");
        }

        $zip->close();
    }

    /** @param  list<string>  $paths */
    private function files(array $paths): void
    {
        foreach ($paths as $path) {
            @mkdir(dirname("{$this->root}/dir/{$path}"), 0777, true);
            file_put_contents("{$this->root}/dir/{$path}", 'x');
        }
    }

    /** @return list<string> */
    private function unpacked(): array
    {
        exec('cd '.escapeshellarg("{$this->root}/dir").' && find versions libraries | sort', $found);

        return array_values(array_filter($found, fn (string $path): bool => is_file("{$this->root}/dir/{$path}") || count((array) scandir("{$this->root}/dir/{$path}")) === 2));
    }

    private function noteOldFiles(Software $old): void
    {
        $script = $this->prepare($old, new InstallPlan(Software::Vanilla, '26.4', 'Vanilla 26.4', [$this->jar(sha1('new jar'))]));
        $this->assertSame([0, ''], $this->runPart($script, '# What the old version runs on', '# Update the saved world'));
    }

    /** @return array{0: int, 1: string} */
    private function dropOldFiles(Software $running): array
    {
        return $this->runPart(WorldSync::saveFiles($this->server($running), $this->storage())['/root/.mvm/save.sh'][0], 'bundled() {', '# Zipped as the minecraft user');
    }

    public function test_an_updates_save_drops_the_files_only_the_old_version_used(): void
    {
        $this->bundler('server.jar', '26.3/server-26.3.jar', ['a/one/1.0/one-1.0.jar', 'a/two/1.0/two-1.0.jar']);
        $this->files(['versions/26.3/server-26.3.jar', 'libraries/a/one/1.0/one-1.0.jar', 'libraries/a/two/1.0/two-1.0.jar']);
        $this->noteOldFiles(Software::Vanilla);

        $this->bundler('server.jar', '26.4/server-26.4.jar', ['a/one/1.1/one-1.1.jar', 'a/two/1.0/two-1.0.jar']);
        $this->files(['versions/26.4/server-26.4.jar', 'libraries/a/one/1.1/one-1.1.jar', 'libraries/plugin/lib.jar']);

        $this->assertSame([0, 'Removed 2 files only the old version used.'], $this->dropOldFiles(Software::Vanilla));
        // The plugin's own library was on neither list. No empty folders stay behind.
        $this->assertSame(['libraries/a/one/1.1/one-1.1.jar', 'libraries/a/two/1.0/two-1.0.jar', 'libraries/plugin/lib.jar', 'versions/26.4/server-26.4.jar'], $this->unpacked());
        $this->assertStringEqualsFile("{$this->root}/dir/world/level.dat", 'the world');
        $this->assertStringEqualsFile("{$this->root}/dir/plugins/shop.jar", 'a plugin');

        // A save that's tried again has nothing left to do.
        $this->assertSame([0, 'Removed 0 files only the old version used.'], $this->dropOldFiles(Software::Vanilla));
    }

    public function test_paper_also_runs_on_mojangs_own_jar(): void
    {
        mkdir("{$this->root}/dir/cache");
        $this->bundler('server.jar', '26.3/paper-26.3.jar', ['p/1/p-1.jar'], 'mojang_26.3.jar');
        $this->bundler('cache/mojang_26.3.jar', '26.3/server-26.3.jar', ['m/1/m-1.jar', 'm/k/k.jar']);
        $this->files(['versions/26.3/paper-26.3.jar', 'libraries/p/1/p-1.jar', 'libraries/m/1/m-1.jar', 'libraries/m/k/k.jar']);
        $this->noteOldFiles(Software::Paper);

        $this->bundler('server.jar', '26.4/paper-26.4.jar', ['p/2/p-2.jar'], 'mojang_26.4.jar');
        $this->files(['versions/26.4/paper-26.4.jar', 'libraries/p/2/p-2.jar', 'libraries/m/2/m-2.jar', 'cache/patched.jar']);

        // Without the jar its list names, nobody knows what else it needs: everything stays.
        [$exit, $output] = $this->dropOldFiles(Software::Paper);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString("the old version's stay", $output);
        $this->assertFileExists("{$this->root}/dir/versions/26.3/paper-26.3.jar");

        $this->bundler('cache/mojang_26.4.jar', '26.4/server-26.4.jar', ['m/2/m-2.jar', 'm/k/k.jar']);
        $this->assertSame([0, 'Removed 4 files only the old version used.'], $this->dropOldFiles(Software::Paper));
        $this->assertSame(['libraries/m/2/m-2.jar', 'libraries/m/k/k.jar', 'libraries/p/2/p-2.jar', 'versions/26.4/paper-26.4.jar'], $this->unpacked());
        // Mojang's old jar goes too (#6657), and nothing else in cache/.
        $this->assertSame(['mojang_26.4.jar', 'patched.jar'], array_values(array_diff((array) scandir("{$this->root}/dir/cache"), ['.', '..'])));
    }

    public function test_a_newer_build_of_the_same_paper_version_keeps_mojangs_jar(): void
    {
        mkdir("{$this->root}/dir/cache");
        $this->bundler('server.jar', '26.3/paper-26.3.jar', ['p/1/p-1.jar'], 'mojang_26.3.jar');
        $this->bundler('cache/mojang_26.3.jar', '26.3/server-26.3.jar', ['m/m.jar']);
        $this->files(['versions/26.3/paper-26.3.jar', 'libraries/p/1/p-1.jar', 'libraries/m/m.jar']);
        $this->noteOldFiles(Software::Paper);
        $this->bundler('server.jar', '26.3/paper-26.3.jar', ['p/2/p-2.jar'], 'mojang_26.3.jar');

        $this->assertSame([0, 'Removed 1 files only the old version used.'], $this->dropOldFiles(Software::Paper));
        $this->assertFileExists("{$this->root}/dir/cache/mojang_26.3.jar");
    }

    public function test_a_server_that_leaves_paper_drops_mojangs_jar(): void
    {
        mkdir("{$this->root}/dir/cache");
        $this->bundler('server.jar', '26.3/paper-26.3.jar', ['p/p.jar'], 'mojang_26.3.jar');
        $this->bundler('cache/mojang_26.3.jar', '26.3/server-26.3.jar', ['m/m.jar']);
        $this->files(['libraries/p/p.jar', 'libraries/m/m.jar']);
        $this->noteOldFiles(Software::Paper);
        $this->bundler('server.jar', '26.4/server-26.4.jar', ['m/m.jar']);

        $this->assertSame([0, 'Removed 2 files only the old version used.'], $this->dropOldFiles(Software::Vanilla));
        $this->assertFileDoesNotExist("{$this->root}/dir/cache/mojang_26.3.jar");
        $this->assertFileExists("{$this->root}/dir/libraries/m/m.jar");
    }

    public function test_fabrics_loader_libraries_are_in_its_manifest(): void
    {
        $launcher = function (string $loader): void {
            $zip = new \ZipArchive;
            $zip->open("{$this->root}/dir/fabric-server-launch.jar", \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            // Manifest lines are cut at 72 bytes and go on after a space.
            $line = "Class-Path: libraries/f/loader/{$loader}/loader-{$loader}.jar libraries/f/asm/9/asm-9.jar";
            $zip->addFromString('META-INF/MANIFEST.MF', "Manifest-Version: 1.0\r\n".substr($line, 0, 40)."\r\n ".substr($line, 40)."\r\nMain-Class: x\r\n");
            $zip->close();
        };
        $launcher('0.1');
        $this->bundler('server.jar', '26.3/server-26.3.jar', ['a/a.jar']);
        $this->files(['versions/26.3/server-26.3.jar', 'libraries/a/a.jar', 'libraries/f/loader/0.1/loader-0.1.jar', 'libraries/f/asm/9/asm-9.jar']);
        $this->noteOldFiles(Software::Fabric);

        $launcher('0.2');
        $this->bundler('server.jar', '26.4/server-26.4.jar', ['a/a.jar']);
        $this->files(['versions/26.4/server-26.4.jar', 'libraries/f/loader/0.2/loader-0.2.jar']);

        $this->assertSame([0, 'Removed 2 files only the old version used.'], $this->dropOldFiles(Software::Fabric));
        $this->assertSame(['libraries/a/a.jar', 'libraries/f/asm/9/asm-9.jar', 'libraries/f/loader/0.2/loader-0.2.jar', 'versions/26.4/server-26.4.jar'], $this->unpacked());
    }

    public function test_a_jars_list_can_only_name_files_in_versions_and_libraries(): void
    {
        $this->bundler('server.jar', '../world/level.dat', ['../plugins/shop.jar', 'x/../../server.properties']);
        $this->noteOldFiles(Software::Vanilla);
        file_put_contents("{$this->root}/m/old-files", "plugins/shop.jar\n/etc/hosts\n", FILE_APPEND);
        $this->bundler('server.jar', '26.4/server-26.4.jar', ['a/a.jar']);
        $this->files(['versions/26.4/server-26.4.jar', 'libraries/x/a.jar']);

        $this->assertSame([0, 'Removed 0 files only the old version used.'], $this->dropOldFiles(Software::Vanilla));

        foreach (['world/level.dat', 'plugins/shop.jar', 'server.properties'] as $file) {
            $this->assertFileExists("{$this->root}/dir/{$file}");
        }
    }

    public function test_only_an_updates_save_drops_anything(): void
    {
        // server.jar has no lists (a broken or very old one): the update goes on without a note.
        $this->noteOldFiles(Software::Vanilla);
        $this->assertFileDoesNotExist("{$this->root}/m/old-files");
        $this->files(['versions/26.3/server-26.3.jar', 'libraries/a/a.jar']);
        $this->assertSame([0, ''], $this->dropOldFiles(Software::Vanilla));
        $this->assertCount(2, $this->unpacked());

        $this->assertStringNotContainsString('old-files', WorldSync::prepareFiles($this->server(Software::Vanilla), null, null, null, new InstallPlan(Software::Vanilla, '26.3', 'Vanilla 26.3', [$this->jar(sha1('new jar'))]))['/root/.mvm/prepare.sh'][0]);
        $this->assertStringNotContainsString('old-files', WorldSync::saveFiles($this->server(Software::Custom), $this->storage())['/root/.mvm/save.sh'][0]);
    }
}
