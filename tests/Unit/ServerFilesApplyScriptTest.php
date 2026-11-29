<?php

namespace Tests\Unit;

use App\Servers\ServerFiles;
use App\Servers\WorldSync;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * prepare.sh's apply step (#5377), run for real with `sh` in a temp folder: the app's files
 * land over the world's, and the log says whether Minecraft will check the whitelist (#5402:
 * a whitelist saved while white-list stays false lets everyone in, which looked like the
 * edit never applied).
 */
class ServerFilesApplyScriptTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $sh = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where sh 2>NUL' : 'command -v sh 2>/dev/null'));

        if ($sh === '') {
            $this->markTestSkipped('No sh here (CI runs it).');
        }

        $this->root = str_replace(DIRECTORY_SEPARATOR, '/', sys_get_temp_dir()).'/mvm-apply-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/m/files', 0777, true);
        mkdir($this->root.'/dir', 0777, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($files as $file) {
                $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }

            rmdir($this->root);
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, string>  $app  the app's files (/root/.mvm/files)
     * @param  array<string, string>  $world  the world's own files
     */
    private function apply(array $app, array $world): string
    {
        foreach ($app as $name => $contents) {
            file_put_contents("{$this->root}/m/files/{$name}", $contents);
        }

        foreach ($world as $name => $contents) {
            file_put_contents("{$this->root}/dir/{$name}", $contents);
        }

        mkdir($this->root.'/m/work');
        $script = $this->root.'/apply.sh';
        file_put_contents($script, "set -eu\nM='{$this->root}/m'\nDIR='{$this->root}/dir'\n".ServerFiles::applyScript());

        $output = [];
        exec('sh '.escapeshellarg($script).' 2>&1', $output, $exit);
        $this->assertSame(0, $exit, implode("\n", $output));

        return implode("\n", $output);
    }

    private function whitelist(int $players): string
    {
        $entries = [];

        for ($i = 0; $i < $players; $i++) {
            $entries[] = ['uuid' => sprintf('00000000-0000-0000-0000-%012d', $i), 'name' => "Player{$i}"];
        }

        return json_encode($entries, JSON_PRETTY_PRINT)."\n";
    }

    public function test_a_whitelist_with_white_list_on_says_so(): void
    {
        $out = $this->apply(
            ['whitelist.json' => $this->whitelist(2), 'server.properties' => "white-list=true\n"],
            ['server.properties' => "motd=Hi\nwhite-list=false\n"],
        );

        $this->assertStringContainsString('Wrote whitelist.json from the app.', $out);
        $this->assertStringContainsString('Whitelist on: 2 players in whitelist.json.', $out);
        $this->assertSame($this->whitelist(2), file_get_contents("{$this->root}/dir/whitelist.json"));
        $this->assertSame("motd=Hi\nwhite-list=true\n", file_get_contents("{$this->root}/dir/server.properties"));
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function whitelistOff(): array
    {
        return [
            'the world has it off' => [['server.properties' => "white-list=false\n"]],
            'a fresh install (no server.properties yet)' => [[]],
        ];
    }

    #[DataProvider('whitelistOff')]
    public function test_a_whitelist_minecraft_wont_check_is_named_in_the_log(array $world): void
    {
        $out = $this->apply(['whitelist.json' => $this->whitelist(1)], $world);

        $this->assertStringContainsString('Wrote whitelist.json from the app.', $out);
        $this->assertStringContainsString("whitelist.json has 1 player, but white-list isn't true in server.properties: anyone can join.", $out);
    }

    public function test_spaced_properties_count_as_on(): void
    {
        $out = $this->apply([], ['whitelist.json' => $this->whitelist(3), 'server.properties' => "# comment\nwhite-list = true\n"]);

        $this->assertStringContainsString('Whitelist on: 3 players in whitelist.json.', $out);
    }

    /**
     * Make $link point at $target, or skip where the OS won't (Windows without the right).
     */
    private function link(string $target, string $link): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('No symbolic links on Windows without a special right (CI makes them).');
        }

        $this->assertTrue(symlink($target, $link) && is_link($link));
    }

    public function test_the_apps_files_never_go_through_a_link(): void
    {
        file_put_contents("{$this->root}/outside.txt", "root-only\n");
        $this->link("{$this->root}/outside.txt", "{$this->root}/dir/server.properties");
        $this->link("{$this->root}/outside.txt", "{$this->root}/dir/ops.json");

        $this->apply(['server.properties' => "motd=Hi\n", 'ops.json' => "[]\n"], []);

        // #5527: root replaced the links with files and left what they pointed at alone.
        $this->assertSame("root-only\n", file_get_contents("{$this->root}/outside.txt"));
        $this->assertFalse(is_link("{$this->root}/dir/server.properties"));
        $this->assertFalse(is_link("{$this->root}/dir/ops.json"));
        $this->assertSame("motd=Hi\n", file_get_contents("{$this->root}/dir/server.properties"));
        $this->assertSame("[]\n", file_get_contents("{$this->root}/dir/ops.json"));
    }

    public function test_links_in_the_server_folder_are_removed_and_named(): void
    {
        file_put_contents("{$this->root}/outside.txt", "root-only\n");
        mkdir("{$this->root}/dir/world");
        file_put_contents("{$this->root}/dir/world/level.dat", 'level');
        $this->link("{$this->root}/outside.txt", "{$this->root}/dir/eula.txt");
        $this->link('/etc', "{$this->root}/dir/world/etc");

        mkdir($this->root.'/m/work');
        $script = $this->root.'/unlink.sh';
        file_put_contents($script, "set -eu\nM='{$this->root}/m'\nDIR='{$this->root}/dir'\n".WorldSync::unlinkScript());
        exec('sh '.escapeshellarg($script).' 2>&1', $output, $exit);
        $out = implode("\n", $output);

        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('Removed the symbolic link eula.txt', $out);
        $this->assertStringContainsString('Removed the symbolic link world/etc', $out);
        $this->assertFileDoesNotExist("{$this->root}/dir/eula.txt");
        $this->assertFalse(is_link("{$this->root}/dir/world/etc"));
        $this->assertSame('level', file_get_contents("{$this->root}/dir/world/level.dat"));
        $this->assertSame("root-only\n", file_get_contents("{$this->root}/outside.txt"));
    }

    /**
     * The port step after the apply step (#6119), run with real sh.
     */
    private function port(?string $properties): string
    {
        if ($properties !== null) {
            file_put_contents("{$this->root}/dir/server.properties", $properties);
        }

        mkdir($this->root.'/m/work');
        $script = $this->root.'/port.sh';
        file_put_contents($script, "set -eu\nM='{$this->root}/m'\nDIR='{$this->root}/dir'\n".ServerFiles::portScript(25565));
        exec('sh '.escapeshellarg($script).' 2>&1', $output, $exit);
        $out = implode("\n", $output);
        $this->assertSame(0, $exit, $out);

        return $out;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function otherPorts(): array
    {
        return [
            // Shay's fakezone-smp import from another host (Nov 29).
            'another host\'s port' => ["motd=Fakezone\nserver-port=25584\nlevel-name=world\n", "motd=Fakezone\nserver-port=25565\nlevel-name=world\n", '25584'],
            'spaced and CRLF' => ["#Minecraft server properties\r\nserver-port = 25600\r\nmotd=x\r\n", "#Minecraft server properties\r\nserver-port=25565\nmotd=x\r\n", '25600'],
            'colon, indented, twice' => ["  server-port:30000\nmotd=x\nserver-port=1\n", "server-port=25565\nmotd=x\n", '30000'],
        ];
    }

    #[DataProvider('otherPorts')]
    public function test_another_server_port_is_set_to_the_apps_port(string $world, string $expected, string $old): void
    {
        $out = $this->port($world);

        $this->assertStringContainsString("server.properties had server-port={$old}: set it to 25565, the port the app checks.", $out);
        $this->assertSame($expected, file_get_contents("{$this->root}/dir/server.properties"));
    }

    public function test_the_apps_port_no_key_or_no_file_is_left_alone(): void
    {
        foreach (["motd=x\nserver-port=25565\n", "motd=x\nserver-portal=1\nquery.port=25584\n"] as $properties) {
            $this->assertSame('', $this->port($properties));
            $this->assertSame($properties, file_get_contents("{$this->root}/dir/server.properties"));
            rmdir($this->root.'/m/work');
        }

        unlink("{$this->root}/dir/server.properties");
        $this->assertSame('', $this->port(null));
        $this->assertFileDoesNotExist("{$this->root}/dir/server.properties");
    }

    public function test_an_empty_whitelist_says_nothing(): void
    {
        $out = $this->apply(['whitelist.json' => "[]\n"], ['server.properties' => "white-list=false\n"]);

        $this->assertStringNotContainsString('anyone can join', $out);
        $this->assertStringNotContainsString('Whitelist on', $out);
    }
}
