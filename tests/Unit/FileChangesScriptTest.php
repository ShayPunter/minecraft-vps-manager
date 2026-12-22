<?php

namespace Tests\Unit;

use App\Enums\FileAction;
use App\Minecraft\Download;
use App\Minecraft\InstallPlan;
use App\Minecraft\Software;
use App\Models\Server;
use App\Models\ServerFileChange;
use App\Models\WorldArchive;
use App\Servers\FileChanges;
use App\Servers\FileRefused;
use App\Servers\WorldSync;
use App\WorldStorage\StorageSettings;
use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The file manager's step of prepare.sh (#6116), cut out of the real script and run with `sh`
 * in a temp folder. Only the download from world storage is a stand-in.
 */
class FileChangesScriptTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Needs a Unix sh (CI runs it).');
        }

        $this->root = sys_get_temp_dir().'/mvm-changes-'.bin2hex(random_bytes(4));

        foreach (['m/work', 'm/changes', 'dir/world/region', 'dir/config', 'outside', 'storage'] as $folder) {
            mkdir("{$this->root}/{$folder}", 0777, true);
        }

        file_put_contents("{$this->root}/dir/config/shop.yml", "old\n");
        file_put_contents("{$this->root}/dir/world/level.dat", 'level');
        file_put_contents("{$this->root}/outside/keep.txt", 'keep');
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

    private function change(int $id, FileAction $action, string $path, ?string $contents = null): ServerFileChange
    {
        $change = new ServerFileChange;
        $change->id = $id;
        $change->action = $action;
        $change->path = $path;

        if ($action === FileAction::Write) {
            $change->contents = $contents;
        } elseif ($action === FileAction::Upload) {
            $change->storage_path = "survival/pending/20261222-190000-upload{$id}.bin";
            $change->size = strlen((string) $contents);
            $change->sha256 = hash('sha256', (string) $contents);
            file_put_contents("{$this->root}/storage/upload{$id}", (string) $contents);
        }

        return $change;
    }

    private function storage(string $driver = 'sftp'): StorageSettings
    {
        return new StorageSettings(driver: $driver, host: 'storage.example.com', port: 22, username: 'u', password: 'p', privateKey: null, root: 'worlds', ftps: true,
            hostKey: 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGZha2Utd29ybGQtc3RvcmFnZS1ob3N0LWtleQ==', bucket: $driver === 's3' ? 'worlds' : null);
    }

    /**
     * @param  list<ServerFileChange>  $changes
     * @param  array<int, string>  $urls
     * @return array<string, array{0: string, 1: int}>
     */
    private function prepare(array $changes, string $driver = 'sftp', array $urls = [], ?InstallPlan $upgrade = null): array
    {
        $server = new Server;
        $server->slug = 'survival';
        $archive = new WorldArchive;
        $archive->path = 'survival/20261222-180000-abcdef-save.zip';
        $archive->size = 9;
        $archive->sha256 = str_repeat('c', 64);

        return WorldSync::prepareFiles($server, $archive, $this->storage($driver), $driver === 's3' ? 'https://s3.example.com/world' : null, $upgrade, upgrade: $upgrade !== null, changes: $changes, changeUrls: $urls);
    }

    /**
     * @param  list<ServerFileChange>  $changes
     * @return array{0: int, 1: string}
     */
    private function apply(array $changes): array
    {
        $files = $this->prepare($changes);

        foreach ($files as $path => [$contents]) {
            if (str_starts_with($path, FileChanges::DIR.'/')) {
                file_put_contents("{$this->root}/m/changes/".basename($path), $contents);
            }
        }

        $script = $files['/root/.mvm/prepare.sh'][0];
        $start = strpos($script, "# The file manager's pending changes");
        $end = strpos($script, '# No symbolic links');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        // fetch <remote> <local>: the last part of the name says which upload.
        $fetch = "fetch() { cp \"{$this->root}/storage/\$(basename \"\$1\" .bin | sed 's/.*-//')\" \"\$2\"; }\n"
            .'command -v sha256sum >/dev/null 2>&1 || sha256sum() { shasum -a 256 "$@"; }'."\n";
        file_put_contents("{$this->root}/step.sh", "set -eu\numask 077\nM='{$this->root}/m'\nDIR='{$this->root}/dir'\n".$fetch.substr($script, $start, $end - $start));
        exec('sh '.escapeshellarg("{$this->root}/step.sh").' 2>&1', $output, $exit);

        return [$exit, implode("\n", $output)];
    }

    public function test_every_kind_of_change_is_applied_in_order(): void
    {
        file_put_contents("{$this->root}/dir/config/start.sh", 'old');
        chmod("{$this->root}/dir/config/start.sh", 0755);

        [$exit, $output] = $this->apply([
            $this->change(1, FileAction::Write, 'config/shop.yml', "price: 5\n"),
            $this->change(2, FileAction::Write, 'config/start.sh', "new\n"),
            $this->change(3, FileAction::Upload, "plugins/Bob's \$HOME `id` plugin.jar", "PK\x03\x04 jar"),
            $this->change(4, FileAction::Folder, 'datapacks/empty'),
            $this->change(5, FileAction::Delete, 'world'),
            $this->change(6, FileAction::Write, 'world/new.txt', 'after the delete'),
            $this->change(7, FileAction::Delete, 'not-there.txt'),
            $this->change(8, FileAction::Write, '-rf', ''),
        ]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringEqualsFile("{$this->root}/dir/config/shop.yml", "price: 5\n");
        $this->assertStringEqualsFile("{$this->root}/dir/config/start.sh", "new\n");
        $this->assertSame(0755, fileperms("{$this->root}/dir/config/start.sh") & 0777);
        $this->assertStringEqualsFile("{$this->root}/dir/plugins/Bob's \$HOME `id` plugin.jar", "PK\x03\x04 jar");
        $this->assertDirectoryExists("{$this->root}/dir/datapacks/empty");
        $this->assertFileDoesNotExist("{$this->root}/dir/world/level.dat");
        $this->assertStringEqualsFile("{$this->root}/dir/world/new.txt", 'after the delete');
        $this->assertFileExists("{$this->root}/dir/-rf");
        $this->assertStringContainsString('Wrote config/shop.yml from the file manager.', $output);
        $this->assertStringContainsString('Deleted world.', $output);
    }

    public function test_an_upload_that_changed_on_storage_stops_the_start(): void
    {
        $change = $this->change(1, FileAction::Upload, 'plugins/shop.jar', 'the jar');
        file_put_contents("{$this->root}/storage/upload1", 'not jar');

        [$exit, $output] = $this->apply([$change]);

        $this->assertSame(FileChanges::EXIT_REFUSED, $exit);
        $this->assertStringContainsString("isn't the same file any more", $output);
        $this->assertFileDoesNotExist("{$this->root}/dir/plugins/shop.jar");
    }

    public function test_a_missing_upload_stops_the_start(): void
    {
        $change = $this->change(1, FileAction::Upload, 'plugins/shop.jar', 'the jar');
        unlink("{$this->root}/storage/upload1");

        [$exit, $output] = $this->apply([$change]);

        $this->assertSame(FileChanges::EXIT_REFUSED, $exit);
        $this->assertStringContainsString("Couldn't download the uploaded plugins/shop.jar", $output);
    }

    public function test_a_file_and_a_folder_in_each_others_place_stop_the_start(): void
    {
        foreach ([
            $this->change(1, FileAction::Write, 'world', 'text'),
            $this->change(1, FileAction::Write, 'config/shop.yml/inside.txt', 'text'),
            $this->change(1, FileAction::Folder, 'config/shop.yml'),
        ] as $change) {
            [$exit, $output] = $this->apply([$change]);
            $this->assertSame(FileChanges::EXIT_REFUSED, $exit, $output);
            $this->assertStringContainsString("The file manager's changes are kept", $output);
        }

        $this->assertStringEqualsFile("{$this->root}/dir/config/shop.yml", "old\n");
    }

    public function test_nothing_goes_through_a_link_out_of_the_folder(): void
    {
        symlink("{$this->root}/outside", "{$this->root}/dir/link");
        symlink("{$this->root}/outside/keep.txt", "{$this->root}/dir/link.txt");

        foreach ([
            $this->change(1, FileAction::Write, 'link/keep.txt', 'gone'),
            $this->change(1, FileAction::Delete, 'link/keep.txt'),
            $this->change(1, FileAction::Write, 'link.txt', 'gone'),
        ] as $change) {
            [$exit, $output] = $this->apply([$change]);
            $this->assertSame(FileChanges::EXIT_REFUSED, $exit, $output);
        }

        $this->assertStringEqualsFile("{$this->root}/outside/keep.txt", 'keep');
    }

    public function test_they_come_after_the_world_and_before_an_update_and_the_pages_settings(): void
    {
        $plan = new InstallPlan(Software::Vanilla, '26.3', 'Vanilla 26.3', [new Download('https://piston-data.mojang.com/v1/objects/x/server.jar', 'server.jar', 'sha1', str_repeat('0', 40))]);
        $files = $this->prepare([$this->change(7, FileAction::Write, 'a.txt', "secret text\n")], upgrade: $plan);
        $script = $files['/root/.mvm/prepare.sh'][0];
        $places = array_map(fn (string $needle): int|false => strpos($script, $needle), [
            'cp -a "$src/." "$DIR/"', "change_write 7 'a.txt'", '# Update the saved world', "# The admin's changes from the app",
        ]);
        $sorted = $places;
        sort($sorted);

        $this->assertNotContains(false, $places);
        $this->assertSame($sorted, $places);
        // Contents go in a file of their own, which the script cleans up.
        $this->assertStringNotContainsString('secret text', $script);
        $this->assertSame(["secret text\n", 0600], $files[FileChanges::DIR.'/7']);
        $this->assertStringContainsString('"$M/changes" ', $script);
    }

    public function test_s3_uploads_come_from_their_own_link(): void
    {
        $change = $this->change(3, FileAction::Upload, 'plugins/shop.jar', 'the jar');
        $files = $this->prepare([$change], 's3', [3 => 'https://s3.example.com/upload?X-Amz-Signature=abc']);

        $this->assertSame(["url = \"https://s3.example.com/upload?X-Amz-Signature=abc\"\n", 0600], $files[FileChanges::DIR.'/3.conf']);
        $this->assertStringNotContainsString('X-Amz-Signature', $files['/root/.mvm/prepare.sh'][0]);
        $this->assertStringContainsString('change_fetch() { cu --config "$M/changes/$1.conf" -o "$3"; }', $files['/root/.mvm/prepare.sh'][0]);
    }

    public function test_no_changes_leave_the_script_as_it_was(): void
    {
        $this->assertStringNotContainsString('change_', $this->prepare([])['/root/.mvm/prepare.sh'][0]);
    }

    public function test_a_bad_path_or_upload_never_reaches_the_script(): void
    {
        try {
            $this->prepare([$this->change(1, FileAction::Delete, '../other')]);
            $this->fail('A path outside the folder was accepted.');
        } catch (FileRefused) {
            $this->addToAssertionCount(1);
        }

        $change = $this->change(1, FileAction::Upload, 'a.jar', 'x');
        $change->storage_path = "survival/pending/x' ; reboot; '.bin";
        $this->expectException(InvalidArgumentException::class);
        $this->prepare([$change]);
    }
}
