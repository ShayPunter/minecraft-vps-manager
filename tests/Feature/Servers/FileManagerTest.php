<?php

namespace Tests\Feature\Servers;

use App\Enums\RunStatus;
use App\Models\Server;
use App\Models\ServerFileChange;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\Models\WorldStorageSetting;
use App\Servers\FakeRemoteShell;
use App\Servers\FileChanges;
use App\Servers\FileManager;
use App\Servers\RemoteShell;
use App\Servers\ServerLauncher;
use App\Servers\WorldSync;
use App\WorldStorage\Archives;
use App\WorldStorage\WorldStorage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;
use ZipArchive;

/**
 * The file manager for a stopped server's saved folder (#6116).
 */
class FileManagerTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    private User $admin;

    private WorldStorageSetting $setting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting = $this->useFakeWorldStorage();
        Notification::fake();
        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);
    }

    private function disk(): Filesystem
    {
        return $this->app->make(WorldStorage::class)->disk();
    }

    private function shell(): FakeRemoteShell
    {
        $shell = $this->app->make(RemoteShell::class);
        $this->assertInstanceOf(FakeRemoteShell::class, $shell);

        return $shell;
    }

    /**
     * @param  array<string, string>  $files
     */
    private function zip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mvm-zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }

        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    private function addWorld(Server $server, string $bytes, string $suffix = 'save.zip', bool $checked = true): WorldArchive
    {
        $archives = $this->app->make(Archives::class);
        $path = $archives->newPath($server, $suffix);
        $this->disk()->put($path, $bytes);

        return $archives->record($server, $path, strlen($bytes), $checked ? hash('sha256', $bytes) : null, $checked ? 'save' : 'import');
    }

    private function server(): Server
    {
        $server = Server::factory()->create(['name' => 'Survival', 'slug' => 'survival']);
        $this->addWorld($server, $this->zip([
            'server.properties' => "motd=mine\n",
            'config/shop.yml' => "price: 1\n",
            'config/deep/a.txt' => 'a',
            'world/level.dat' => "\x00binary",
            'icon.txt' => "\xff\xfe\x00",
            'big.log' => str_repeat('x', FileManager::MAX_TEXT_BYTES + 1),
        ]));

        return $server->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function send(string $method, string $uri, array $data = []): array
    {
        // A save names the version it replaces (#6753): "not there yet" unless a test says.
        $data = $uri === '/content' && $method === 'PUT' ? ['version' => '', ...$data] : $data;

        return $this->json($method, "/admin/servers/survival/files{$uri}", $data)->assertOk()->json();
    }

    /**
     * @return array<string, string|null> name => what changed
     */
    private function names(string $folder = ''): array
    {
        $answer = $this->send('GET', '?'.http_build_query(['folder' => $folder]));
        $this->assertArrayNotHasKey('error', $answer);

        return array_column($answer['entries'], 'change', 'name');
    }

    private function content(string $path): array
    {
        return $this->send('GET', '/content?'.http_build_query(['path' => $path]));
    }

    private function upload(string $name, string $contents, string $folder = ''): array
    {
        return $this->post('/admin/servers/survival/files/upload', ['folder' => $folder, 'file' => UploadedFile::fake()->createWithContent($name, $contents)], ['Accept' => 'application/json'])->assertOk()->json();
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function pending(): array
    {
        return array_values(ServerFileChange::query()->orderBy('id')->get()->map(fn (ServerFileChange $c): array => [$c->action->value, $c->path])->all());
    }

    /** Start it and let the fake VPS boot. */
    private function startRun(Server $server): ServerRun
    {
        $launcher = $this->app->make(ServerLauncher::class);
        $run = $launcher->start($server, $this->admin, '127.0.0.1')->refresh();
        $run->status = RunStatus::Starting;
        $run->ipv4 = '203.0.113.9';
        $run->save();
        $launcher->prepare($run);

        return $run->refresh();
    }

    public function test_only_admins_reach_it(): void
    {
        $this->server();
        $urls = [['GET', ''], ['GET', '/content?path=a'], ['GET', '/download?path=a'], ['PUT', '/content'], ['POST', '/upload'], ['POST', '/folder'], ['DELETE', ''], ['DELETE', '/changes']];

        $this->actingAs(User::factory()->create());

        foreach ($urls as [$method, $uri]) {
            $this->json($method, "/admin/servers/survival/files{$uri}")->assertNotFound();
        }

        $this->app['auth']->forgetGuards();

        foreach ($urls as [$method, $uri]) {
            $this->json($method, "/admin/servers/survival/files{$uri}")->assertUnauthorized();
        }
    }

    public function test_it_lists_folders_first_and_opens_text_files(): void
    {
        $this->server();
        $answer = $this->send('GET', '');

        $this->assertSame(['config', 'world', 'big.log', 'icon.txt', 'server.properties'], array_column($answer['entries'], 'name'));
        $this->assertSame(10, $answer['entries'][4]['size']);
        $this->assertSame(['deep' => null, 'shop.yml' => null], $this->names('config'));

        $this->assertSame("price: 1\n", $this->content('config/shop.yml')['contents']);
        $this->assertNull($this->content('config/shop.yml')['note']);
        $this->assertStringContainsString('win over', $this->content('server.properties')['note']);
        $this->assertSame("level.dat isn't a text file.", $this->content('world/level.dat')['error']);
        $this->assertSame("icon.txt isn't a text file.", $this->content('icon.txt')['error']);
        $this->assertStringContainsString('too big', $this->content('big.log')['error']);
        $this->assertSame("There's no file nope.txt.", $this->content('nope.txt')['error']);
        $this->assertSame("There's no folder nope.", $this->send('GET', '?folder=nope')['error']);
    }

    public function test_a_small_targz_world_works_too(): void
    {
        $server = Server::factory()->create(['name' => 'Survival', 'slug' => 'survival']);
        $folder = sys_get_temp_dir().'/mvm-tar-'.bin2hex(random_bytes(4));
        mkdir("{$folder}/Pack/config", 0777, true);
        file_put_contents("{$folder}/Pack/run.sh", "#!/bin/sh\n");
        file_put_contents("{$folder}/Pack/config/a.toml", 'a = 1');
        exec('COPYFILE_DISABLE=1 tar -czf '.escapeshellarg("{$folder}.tgz").' -C '.escapeshellarg($folder).' Pack');
        $this->addWorld($server, (string) file_get_contents("{$folder}.tgz"), 'upload.tar.gz');
        array_map(unlink(...), ["{$folder}/Pack/run.sh", "{$folder}/Pack/config/a.toml", "{$folder}.tgz"]);
        array_map(rmdir(...), ["{$folder}/Pack/config", "{$folder}/Pack", $folder]);

        $this->assertSame(['config' => null, 'run.sh' => null], $this->names());
        $this->assertSame('a = 1', $this->content('config/a.toml')['contents']);
        $this->assertSame('a = 1', $this->download('config/a.toml')->streamedContent());
        $this->assertSame("#!/bin/sh\n", $this->download('run.sh')->streamedContent());
    }

    public function test_edits_wait_as_changes_and_never_touch_the_archive(): void
    {
        $server = $this->server();
        $archive = $server->currentWorldArchive;
        $before = $this->disk()->get($archive->path);

        // Exactly what was typed: leading spaces and the last newline stay.
        $this->send('PUT', '/content', ['path' => 'config/shop.yml', 'contents' => "  price: 2\r\n\n", 'version' => hash('sha256', "price: 1\n")]);
        $this->send('PUT', '/content', ['path' => 'config/shop.yml', 'contents' => "  price: 3\r\n\n", 'version' => hash('sha256', "  price: 2\r\n\n")]);
        $this->upload('shop.jar', "PK\x03\x04jar", 'plugins');
        $this->send('POST', '/folder', ['path' => 'datapacks']);
        $answer = $this->send('DELETE', '', ['path' => 'world']);

        $this->assertSame([['write', 'config/shop.yml'], ['upload', 'plugins/shop.jar'], ['folder', 'datapacks'], ['delete', 'world']], $this->pending());
        $this->assertSame($this->admin->name, $answer['pending']['list'][0]['by']);
        $this->assertFalse($answer['pending']['applied']);
        $this->assertSame(['config' => null, 'datapacks' => 'new', 'plugins' => 'new', 'big.log' => null, 'icon.txt' => null, 'server.properties' => null], $this->names());
        $this->assertSame(['deep' => null, 'shop.yml' => 'changed'], $this->names('config'));
        $this->assertSame("  price: 3\r\n\n", $this->content('config/shop.yml')['contents']);
        $this->assertSame("There's no folder world.", $this->send('GET', '?folder=world')['error']);
        $this->assertSame("There's no file world/notes.txt.", $this->content('world/notes.txt')['error']);

        $stored = ServerFileChange::query()->where('action', 'upload')->sole()->storage_path;
        $this->assertStringStartsWith('survival/pending/', $stored);
        $this->assertSame("PK\x03\x04jar", $this->disk()->get($stored));
        $this->assertSame($before, $this->disk()->get($archive->path));

        $this->get('/admin/servers/survival/edit')->assertInertia(fn ($page) => $page->where('world.fileChanges', 4));
    }

    public function test_a_save_is_refused_when_someone_else_changed_the_file_since(): void
    {
        $server = $this->server();
        $opened = $this->content('config/shop.yml')['version'];
        $this->assertSame(hash('sha256', "price: 1\n"), $opened);

        // Bea saves first. This page still has the version from before.
        $bea = User::factory()->admin()->create(['name' => 'Bea']);
        $this->actingAs($bea)->send('PUT', '/content', ['path' => 'config/shop.yml', 'contents' => "price: 2\n", 'version' => $opened]);
        $this->actingAs($this->admin);
        $mine = ['path' => 'config/shop.yml', 'contents' => "price: 3\n"];
        $answer = $this->send('PUT', '/content', [...$mine, 'version' => $opened]);

        $this->assertStringContainsString('was changed since it was opened', $answer['error']);
        $this->assertSame(hash('sha256', "price: 2\n"), $answer['conflict']['version']);
        $this->assertSame('Bea', $answer['conflict']['by']);
        $this->assertNotNull($answer['conflict']['at']);
        $this->assertSame("price: 2\n", $this->content('config/shop.yml')['contents']);

        // Overwrite names Bea's version. It only counts while that's still what is there.
        $this->upload('shop.yml', "price: 4\n", 'config');
        $answer = $this->send('PUT', '/content', [...$mine, 'version' => $answer['conflict']['version']]);
        $this->assertSame($this->admin->name, $answer['conflict']['by']);
        $this->assertArrayNotHasKey('error', $this->send('PUT', '/content', [...$mine, 'version' => $answer['conflict']['version']]));
        $this->assertSame("price: 3\n", $this->content('config/shop.yml')['contents']);

        // The same save sent twice (its answer got lost) isn't a conflict.
        $this->assertArrayNotHasKey('error', $this->send('PUT', '/content', [...$mine, 'version' => $opened]));

        // Deleted since: it says so, and '' puts it back.
        $this->send('DELETE', '', ['path' => 'config/shop.yml']);
        $answer = $this->send('PUT', '/content', [...$mine, 'version' => hash('sha256', "price: 3\n")]);
        $this->assertStringContainsString("isn't there any more", $answer['error']);
        $this->assertSame('', $answer['conflict']['version']);
        $this->assertArrayNotHasKey('error', $this->send('PUT', '/content', [...$mine, 'version' => '']));

        // Another saved world: nobody to name.
        $this->send('DELETE', '/changes');
        $this->addWorld($server, $this->zip(['config/shop.yml' => "price: 9\n", 'a.txt' => 'a']), 'upload.zip');
        $answer = $this->send('PUT', '/content', [...$mine, 'version' => $opened]);
        $this->assertSame(['path' => 'config/shop.yml', 'version' => hash('sha256', "price: 9\n"), 'by' => null, 'at' => null], $answer['conflict']);
    }

    private function download(string $path): TestResponse
    {
        return $this->get('/admin/servers/survival/files/download?'.http_build_query(['path' => $path]))->assertOk();
    }

    public function test_any_file_can_be_downloaded_but_never_shown_as_a_page(): void
    {
        $server = $this->server();
        $left = glob(sys_get_temp_dir().'/mvm-file*');

        $response = $this->download('world/level.dat')->assertDownload('level.dat');
        $this->assertSame("\x00binary", $response->streamedContent());
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(FileManager::MAX_TEXT_BYTES + 1, strlen($this->download('big.log')->streamedContent()));

        // As the next start will leave it: an edit, an upload (HTML stays a download), a delete.
        $this->send('PUT', '/content', ['path' => 'config/shop.yml', 'contents' => "price: 2\n", 'version' => hash('sha256', "price: 1\n")]);
        $this->upload('50% "Käse".html', '<script>alert(1)</script>', 'config');
        $this->send('DELETE', '', ['path' => 'icon.txt']);
        $this->assertSame("price: 2\n", $this->download('config/shop.yml')->streamedContent());
        $response = $this->download('config/50% "Käse".html');
        $this->assertSame('<script>alert(1)</script>', $response->streamedContent());
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment;', (string) $response->headers->get('Content-Disposition'));

        foreach (['icon.txt' => "There's no file", 'config' => "There's no file", '../../.env' => "can't be used", '/etc/passwd' => "can't be used", '' => "can't be used"] as $path => $why) {
            $response = $this->download($path);
            $this->assertStringContainsString($why, $response->json('error'));
            $this->assertNull($response->headers->get('Content-Disposition'));
        }

        config(['world_storage.file_download_max_mb' => 0]);
        $this->assertStringContainsString("too big to download here (the limit is 0 MB). It's in the whole world's download", $this->download('config/deep/a.txt')->json('error'));

        // Nothing stays on the app's disk.
        $this->assertSame($left, glob(sys_get_temp_dir().'/mvm-file*'));
        $this->assertNotNull($server->currentWorldArchive);
    }

    public function test_a_save_has_to_name_the_version_it_replaces(): void
    {
        $this->server();

        foreach ([null, 'x', str_repeat('A', 64), str_repeat('a', 64)."\n"] as $version) {
            $answer = $this->send('PUT', '/content', ['path' => 'config/shop.yml', 'contents' => 'x', 'version' => $version]);
            $this->assertStringContainsString("didn't arrive whole", $answer['error']);
        }

        $this->assertSame([], $this->pending());
    }

    public function test_discarding_puts_things_back(): void
    {
        $this->server();
        $this->send('DELETE', '', ['path' => 'config']);
        $this->upload('a.txt', 'uploaded', 'config');
        $this->assertSame(['a.txt' => 'new'], $this->names('config'));
        $this->assertSame('uploaded', $this->content('config/a.txt')['contents']);
        $stored = ServerFileChange::query()->where('action', 'upload')->sole()->storage_path;

        // The delete goes: the saved files are back, next to the upload.
        $delete = ServerFileChange::query()->where('action', 'delete')->sole()->id;
        $this->send('DELETE', "/changes/{$delete}");
        $this->assertSame(['deep' => null, 'a.txt' => 'new', 'shop.yml' => null], $this->names('config'));

        // Deleting something that's only pending just drops it, and its stored file.
        $this->send('DELETE', '', ['path' => 'config/a.txt']);
        $this->assertSame([], $this->pending());
        $this->assertFalse($this->disk()->exists($stored));

        $this->send('POST', '/folder', ['path' => 'one']);
        $this->send('POST', '/folder', ['path' => 'two']);
        $this->send('DELETE', '/changes');
        $this->assertSame([], $this->pending());
    }

    public function test_discarding_all_only_takes_what_the_page_showed(): void
    {
        $this->server();
        $this->send('PUT', '/content', ['path' => 'a.txt', 'contents' => 'a']);
        $shown = array_column($this->send('POST', '/folder', ['path' => 'one'])['pending']['list'], 'id');

        // Another admin adds one while the first is still reading "Discard all 2 changes?".
        $this->upload('new.jar', 'jar');
        $answer = $this->send('DELETE', '/changes', ['ids' => $shown]);

        $this->assertSame(2, $answer['discarded']);
        $this->assertSame([['upload', 'new.jar']], $this->pending());
        $this->assertSame(0, $this->send('DELETE', '/changes', ['ids' => []])['discarded']);
        $this->assertCount(1, $this->pending());
    }

    public function test_another_servers_change_cant_be_discarded(): void
    {
        $this->server();
        $this->send('POST', '/folder', ['path' => 'mine']);
        Server::factory()->create(['slug' => 'other']);
        $id = ServerFileChange::query()->sole()->id;

        $this->json('DELETE', "/admin/servers/other/files/changes/{$id}")->assertOk();

        $this->assertSame([['folder', 'mine']], $this->pending());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function badPaths(): array
    {
        return [
            'parent' => ['../evil'], 'parent inside' => ['config/../../evil'], 'absolute' => ['/etc/passwd'], 'drive' => ['C:/x'],
            'backslash' => ['a\\b'], 'newline' => ["a\nb"], 'null' => ["a\0b"], 'dot' => ['./a'], 'double slash' => ['a//b'], 'folder' => ['config/'],
            'empty' => [''], 'space at the end' => ['a '], 'too long' => [str_repeat('a', 256)], 'escape' => ["a\x1b[31m"],
        ];
    }

    #[DataProvider('badPaths')]
    public function test_paths_outside_the_folder_are_refused(string $path): void
    {
        $this->server();

        foreach ([['PUT', '/content', ['contents' => 'x']], ['POST', '/folder', []], ['DELETE', '', []]] as [$method, $uri, $data]) {
            $this->assertStringContainsString("That name can't be used", $this->send($method, $uri, ['path' => $path, ...$data])['error'], $method.$uri);
        }

        $this->assertSame([], $this->pending());
    }

    public function test_files_and_folders_cant_take_each_others_place(): void
    {
        $this->server();
        $this->upload('new.txt', 'x');

        $this->assertStringContainsString('is a folder', $this->send('PUT', '/content', ['path' => 'config', 'contents' => 'x'])['error']);
        $this->assertStringContainsString('is a file', $this->send('PUT', '/content', ['path' => 'config/shop.yml/x', 'contents' => 'x'])['error']);
        $this->assertStringContainsString('is a file', $this->send('POST', '/folder', ['path' => 'new.txt/x'])['error']);
        $this->assertStringContainsString('already there', $this->send('POST', '/folder', ['path' => 'config'])['error']);
        $this->assertStringContainsString('already there', $this->send('POST', '/folder', ['path' => 'new.txt'])['error']);
        $this->assertStringContainsString("There's no", $this->send('DELETE', '', ['path' => 'nope'])['error']);
        // A refused upload leaves nothing on storage.
        $this->assertStringContainsString('is a folder', $this->upload('config', 'x')['error']);
        $this->assertCount(1, $this->disk()->files('survival/pending'));
    }

    public function test_only_text_up_to_the_limit_is_saved(): void
    {
        $this->server();

        $this->assertStringContainsString("isn't plain text", $this->send('PUT', '/content', ['path' => 'a.txt', 'contents' => "a\0b"])['error']);
        $this->assertStringContainsString('too long', $this->send('PUT', '/content', ['path' => 'a.txt', 'contents' => str_repeat('a', FileManager::MAX_TEXT_BYTES + 1)])['error']);
        $this->assertStringContainsString("didn't arrive", $this->send('PUT', '/content', ['path' => 'a.txt'])['error']);
        config(['world_storage.browser_upload_max_mb' => 1]);
        $this->assertStringContainsString('over the 1 MB limit', $this->upload('big.jar', str_repeat('a', 1024 * 1024 + 1))['error']);
        $this->assertSame([], $this->pending());
    }

    public function test_it_says_why_there_is_nothing_to_show(): void
    {
        $server = Server::factory()->create(['name' => 'Survival', 'slug' => 'survival']);
        $this->assertStringContainsString('No saved world yet', $this->send('GET', '')['error']);

        $this->addWorld($server, $this->zip(['a.txt' => 'a']), 'link.zip', checked: false);
        $this->assertStringContainsString('Available after the first start', $this->send('GET', '')['error']);
        $this->assertStringContainsString('Available after the first start', $this->upload('a.jar', 'x')['error']);
        $this->assertSame([], $this->disk()->allFiles('survival/pending'));

        $this->addWorld($server, 'not a zip');
        $this->assertStringContainsString("zip index can't be read", $this->send('GET', '')['error']);

        $this->addWorld($server, $this->zip(['a.txt' => 'a']));
        $this->setting->forceFill(['driver' => 'ftp', 'host_key' => null])->save();
        $this->assertStringContainsString('needs SFTP or S3', $this->send('GET', '')['error']);
    }

    public function test_a_start_applies_the_changes_and_the_stop_saves_them(): void
    {
        $server = $this->server();
        $this->send('PUT', '/content', ['path' => "config/bob's.yml", 'contents' => "price: 2\n"]);
        $this->upload('shop.jar', 'jar', 'plugins');
        $this->send('DELETE', '', ['path' => 'world']);
        $stored = ServerFileChange::query()->where('action', 'upload')->sole()->storage_path;
        $old = $server->current_world_archive_id;

        $run = $this->startRun($server);

        $this->assertNotNull($run->prepared_at, (string) $run->error);
        $files = array_column($this->shell()->files(), 'contents', 'path');
        $this->assertContains("price: 2\n", $files);
        $this->assertStringContainsString("'plugins/shop.jar'", $files[WorldSync::DIR.'/prepare.sh']);

        // While it runs they can be seen but not changed.
        $answer = $this->send('DELETE', '/changes');
        $this->assertStringContainsString('is busy right now', $answer['error']);
        $this->assertTrue($answer['pending']['applied']);
        $this->assertCount(3, $answer['pending']['list']);

        $this->app->make(ServerLauncher::class)->requestStop($run, 'admin');

        $this->assertSame(RunStatus::Stopped, $run->refresh()->status, (string) $run->error);
        $this->assertSame([], $this->pending());
        $this->assertFalse($this->disk()->exists($stored));
        $this->assertNotSame($old, $server->refresh()->current_world_archive_id);
        // The new saved world has them.
        $this->assertSame("price: 2\n", $this->content("config/bob's.yml")['contents']);
        $this->assertArrayHasKey('shop.jar', $this->names('plugins'));
        $this->assertTrue($server->worldArchives()->whereKey($old)->exists());
    }

    public function test_a_failed_start_keeps_the_changes(): void
    {
        $server = $this->server();
        $this->upload('shop.jar', 'jar', 'plugins');
        $stored = ServerFileChange::query()->sole()->storage_path;
        $this->shell()->failMatching(WorldSync::PREPARE_COMMAND, FileChanges::EXIT_REFUSED, 'Couldn\'t write plugins/shop.jar.');

        $run = $this->startRun($server);

        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertStringContainsString("Couldn't write plugins/shop.jar.", (string) $run->error);
        $this->assertSame([['upload', 'plugins/shop.jar']], $this->pending());

        // Set up fine, but Minecraft never came online: nothing was saved, so they stay too.
        $this->shell()->succeed();
        $run = $this->startRun($server);
        $this->app->make(ServerLauncher::class)->abandon($run, 'It never came online.');

        $this->assertSame([['upload', 'plugins/shop.jar']], $this->pending());
        $this->assertFalse($this->send('GET', '')['pending']['applied']);
        $this->assertTrue($this->disk()->exists($stored));
    }

    public function test_s3_starts_get_a_link_per_upload(): void
    {
        $this->setting->forceFill(['driver' => 's3', 'endpoint' => 'https://s3.example.com', 'region' => 'eu', 'bucket' => 'worlds', 'username' => 'key', 'path_style' => true])->save();
        $server = $this->server();
        $this->upload('shop.jar', 'jar', 'plugins');
        $change = ServerFileChange::query()->sole();

        $this->startRun($server);

        $files = array_column($this->shell()->files(), 'contents', 'path');
        $this->assertStringContainsString($change->storage_path, $files[FileChanges::DIR."/{$change->id}.conf"]);
    }

    public function test_changes_made_for_another_world_say_so(): void
    {
        $server = $this->server();
        $this->send('POST', '/folder', ['path' => 'mine']);
        $this->assertFalse($this->send('GET', '')['pending']['other_world']);

        $this->addWorld($server, $this->zip(['a.txt' => 'a']), 'upload.zip');

        $this->assertTrue($this->send('GET', '')['pending']['other_world']);
        $this->assertSame(['mine' => 'new', 'a.txt' => null], $this->names());
    }

    public function test_there_is_a_most_to_wait_at_once(): void
    {
        $server = $this->server();

        for ($i = 0; $i < FileManager::MAX_CHANGES; $i++) {
            ServerFileChange::query()->insert(['server_id' => $server->id, 'action' => 'folder', 'path' => "f{$i}"]);
        }

        $this->assertStringContainsString('the most a start takes', $this->upload('a.txt', 'x')['error']);
        $this->assertSame([], $this->disk()->allFiles('survival/pending'));
    }

    public function test_deleting_the_server_deletes_its_uploads(): void
    {
        $server = $this->server();
        $this->upload('shop.jar', 'jar');
        $stored = ServerFileChange::query()->sole()->storage_path;
        $world = $server->currentWorldArchive->path;

        $this->delete('/admin/servers/survival')->assertRedirect();

        $this->assertFalse($this->disk()->exists($stored));
        $this->assertTrue($this->disk()->exists($world));
        $this->assertSame(0, ServerFileChange::query()->count());
    }
}
