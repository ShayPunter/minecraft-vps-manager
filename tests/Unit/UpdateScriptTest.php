<?php

namespace Tests\Unit;

use App\Minecraft\Download;
use App\Minecraft\InstallPlan;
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
        $installer = new Download('https://maven.fabricmc.net/x/fabric-installer.jar', 'fabric-installer.jar', 'sha256', hash('sha256', 'new jar'), intoServerFolder: false);
        $script = $this->prepare(Software::Fabric, new InstallPlan(Software::Fabric, '26.3', 'Fabric 26.3', [$this->jar(sha1('new jar')), $installer], fabricLoader: '0.20.1'));

        [$exit, $output] = $this->runPart($script, '# Update the saved world', '# No symbolic links');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('server -mcversion 26.3 -loader 0.20.1 -dir', $output);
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

        $this->assertStringNotContainsString('iptables', $this->prepare(Software::Vanilla, $plan));
    }

    public function test_a_saved_world_is_only_installed_over_for_an_update(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->prepare(Software::Vanilla, new InstallPlan(Software::Vanilla, '26.3', 'Vanilla 26.3', [$this->jar(str_repeat('0', 40))]), upgrade: false);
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
}
