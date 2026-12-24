<?php

namespace Tests\Feature\Servers;

use App\Enums\RunStatus;
use App\Enums\UpdateState;
use App\Models\Server;
use App\Models\ServerFileChange;
use App\Models\ServerRun;
use App\Models\ServerRunLog;
use App\Models\User;
use App\Servers\CloudInit;
use App\Servers\CrashGuard;
use App\Servers\FakeRemoteShell;
use App\Servers\FileManager;
use App\Servers\LiveFiles;
use App\Servers\RemoteShell;
use App\Servers\ServerLauncher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

/**
 * The file manager while the server runs (#6496). LiveFilesScriptTest runs its script for real.
 */
class LiveFilesTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    private User $admin;

    private Server $server;

    private ServerRun $run;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeWorldStorage();
        Notification::fake();
        $this->admin = User::factory()->admin()->create(['name' => 'Alex']);
        $this->actingAs($this->admin);
        $this->server = Server::factory()->create(['name' => 'Survival', 'slug' => 'survival']);

        $launcher = $this->app->make(ServerLauncher::class);
        $this->run = $launcher->start($this->server, $this->admin, '127.0.0.1')->refresh();
        $this->run->status = RunStatus::Starting;
        $this->run->ipv4 = '203.0.113.9';
        $this->run->save();
        $launcher->prepare($this->run);
        $this->run->refresh();
        $this->run->status = RunStatus::Online;
        $this->run->online_at = now();
        $this->run->save();
        $this->shell()->forget();
    }

    private function shell(): FakeRemoteShell
    {
        $shell = $this->app->make(RemoteShell::class);
        $this->assertInstanceOf(FakeRemoteShell::class, $shell);

        return $shell;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function send(string $method, string $uri, array $data = []): array
    {
        // A save names the version it replaces (#6753): "not there yet" unless a test says.
        $data = $uri === '/content' && $method === 'PUT' ? ['version' => '', ...$data] : $data;

        return $this->json($method, "/admin/servers/survival/files{$uri}", $method === 'GET' ? $data : ['run' => (string) $this->run->id, ...$data])->assertOk()->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(string $name, string $contents, string $folder = '', array $data = []): array
    {
        return $this->post('/admin/servers/survival/files/upload', [...$data, 'folder' => $folder, 'run' => (string) $this->run->id, 'file' => UploadedFile::fake()->createWithContent($name, $contents)], ['Accept' => 'application/json'])->assertOk()->json();
    }

    /**
     * @return list<string>
     */
    private function names(string $folder = ''): array
    {
        $answer = $this->send('GET', '?'.http_build_query(['folder' => $folder]));
        $this->assertArrayNotHasKey('error', $answer, $answer['error'] ?? '');

        return array_column($answer['entries'], 'name');
    }

    public function test_changes_are_made_on_the_vps_at_once_and_the_stop_saves_them(): void
    {
        $this->assertSame(['world', 'server.properties'], $this->names());

        $this->assertArrayNotHasKey('error', $this->send('POST', '/folder', ['path' => 'plugins']));
        $this->assertArrayNotHasKey('error', $this->upload('shop.jar', 'PK jar', 'plugins'));
        $answer = $this->send('PUT', '/content', ['path' => "bob's.yml", 'contents' => "price: 2\n"]);
        $this->assertArrayNotHasKey('error', $answer);
        $this->assertSame($this->run->id, $answer['run']);

        $this->assertSame(['plugins', 'world', "bob's.yml", 'server.properties'], $this->names());
        $this->assertSame(['shop.jar'], $this->names('plugins'));
        $this->assertSame("price: 2\n", $this->send('GET', '/content?'.http_build_query(['path' => "bob's.yml"]))['contents']);

        // Nothing waits for a next start, and every command used the run's key and host key.
        $this->assertSame(0, ServerFileChange::query()->count());
        $this->assertSame([$this->run->ssh_private_key], array_values(array_unique($this->shell()->keys())));
        $this->assertSame([$this->run->ssh_host_key], array_values(array_unique($this->shell()->hostKeys())));

        $this->app->make(ServerLauncher::class)->requestStop($this->run, 'admin');
        $this->assertSame(RunStatus::Stopped, $this->run->refresh()->status, (string) $this->run->error);

        $answer = $this->send('GET', '/content?'.http_build_query(['path' => "bob's.yml"]));
        $this->assertSame("price: 2\n", $answer['contents']);
        $this->assertNull($answer['run']);
        $this->assertSame(['shop.jar'], $this->names('plugins'));
    }

    public function test_it_works_as_the_minecraft_user_and_keeps_contents_out_of_the_command(): void
    {
        $this->send('PUT', '/content', ['path' => "a'; id; '.yml", 'contents' => 'secret: 1']);

        $command = $this->shell()->commands()[0]['command'];
        $this->assertStringStartsWith("runuser -u minecraft -- sh -c '", $command);
        $this->assertStringContainsString(" mvm-files put '/opt/minecraft/survival' 'a'\\''; id; '\\''.yml' 9 'none' < ".LiveFiles::STAGE_DIR.'/', $command);
        $this->assertStringNotContainsString('secret', $command);
        // The script is one quoted argument.
        $this->assertStringNotContainsString("'", LiveFiles::SCRIPT);

        $file = $this->shell()->files()[0];
        $this->assertSame(['secret: 1', 0600], [$file['contents'], $file['mode']]);
        $this->assertStringContainsString("rm -f {$file['path']};", $command);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function filesInUse(): array
    {
        return array_map(fn (string $path): array => [$path], array_combine($paths = [
            'world/level.dat', 'world/level.dat_old', 'world/session.lock', 'world/region/r.0.0.mca',
            'world_nether/DIM-1/entities/R.1.1.MCA', 'world/playerdata/abc.dat', 'world/data/raids.dat',
        ], $paths));
    }

    #[DataProvider('filesInUse')]
    public function test_files_minecraft_is_writing_cannot_be_changed(string $path): void
    {
        $answers = [
            $this->send('PUT', '/content', ['path' => $path, 'contents' => 'x']),
            $this->send('DELETE', '', ['path' => $path]),
            $this->upload(basename($path), 'x', dirname($path)),
        ];

        foreach ($answers as $answer) {
            $this->assertStringContainsString('Minecraft is using', $answer['error']);
        }

        $this->assertSame([], $this->shell()->commands());
    }

    public function test_bad_names_and_contents_are_refused(): void
    {
        foreach (['../x.yml', '/etc/passwd', "a\nb", 'a//b', ''] as $path) {
            $this->assertStringContainsString("That name can't be used", $this->send('PUT', '/content', ['path' => $path, 'contents' => 'x'])['error']);
            $this->assertStringContainsString("That name can't be used", $this->send('DELETE', '', ['path' => $path])['error']);
        }

        $this->assertStringContainsString('too long', $this->send('PUT', '/content', ['path' => 'a.txt', 'contents' => str_repeat('x', FileManager::MAX_TEXT_BYTES + 1)])['error']);
        $this->assertStringContainsString("isn't a text file", $this->send('GET', '/content?path=server.jar')['error']);
        $this->assertSame([], $this->shell()->commands());
    }

    public function test_what_the_vps_says_is_shown(): void
    {
        $this->shell()->failMatching('mvm-files', LiveFiles::EXIT_REFUSED, "shop is a link, and the file manager does not follow links.\n");
        $this->assertSame('shop is a link, and the file manager does not follow links.', $this->send('PUT', '/content', ['path' => 'shop', 'contents' => 'x'])['error']);

        $this->shell()->succeed();
        $this->shell()->unreachable();
        $this->assertStringContainsString("Couldn't reach the server's folder", $this->send('GET', '')['error']);
    }

    public function test_a_change_made_on_the_other_folder_is_refused(): void
    {
        // The page still showed the saved world.
        $answer = $this->send('PUT', '/content', ['path' => 'a.txt', 'contents' => 'x', 'run' => '']);
        $this->assertStringContainsString('started or stopped since', $answer['error']);

        // It showed the running server, which has stopped.
        $this->app->make(ServerLauncher::class)->requestStop($this->run, 'admin');
        $this->assertStringContainsString('started or stopped since', $this->send('DELETE', '', ['path' => 'server.properties'])['error']);
        $this->assertSame(0, ServerFileChange::query()->count());
    }

    public function test_a_save_is_refused_when_the_file_changed_since(): void
    {
        $this->send('PUT', '/content', ['path' => 'shop.yml', 'contents' => "price: 1\n"]);
        $opened = $this->send('GET', '/content?path=shop.yml')['version'];
        $this->assertSame(hash('sha256', "price: 1\n"), $opened);

        $bea = User::factory()->admin()->create(['name' => 'Bea']);
        $this->actingAs($bea)->send('PUT', '/content', ['path' => 'shop.yml', 'contents' => "price: 2\n", 'version' => $opened]);
        $this->actingAs($this->admin);
        $mine = ['path' => 'shop.yml', 'contents' => "price: 3\n"];
        $answer = $this->send('PUT', '/content', [...$mine, 'version' => $opened]);

        $this->assertStringContainsString('was changed since it was opened', $answer['error']);
        $this->assertSame([hash('sha256', "price: 2\n"), 'Bea'], [$answer['conflict']['version'], $answer['conflict']['by']]);
        $this->assertSame("price: 2\n", $this->send('GET', '/content?path=shop.yml')['contents']);
        $this->assertArrayNotHasKey('error', $this->send('PUT', '/content', [...$mine, 'version' => $answer['conflict']['version']]));

        // Minecraft wrote it again by itself: nobody is named.
        $theirs = hash('sha256', 'written by a plugin');
        $this->shell()->failMatching('mvm-files put', LiveFiles::EXIT_CONFLICT, "conflict:{$theirs}\n");
        $answer = $this->send('PUT', '/content', [...$mine, 'version' => $opened]);
        $this->assertSame(['path' => 'shop.yml', 'version' => $theirs, 'by' => null, 'at' => null], $answer['conflict']);
    }

    public function test_an_upload_only_replaces_a_file_when_told_to(): void
    {
        $this->assertArrayNotHasKey('error', $this->upload('shop.yml', "price: 1\n"));

        $answer = $this->upload('shop.yml', "price: 2\n");
        $this->assertSame('shop.yml', $answer['conflict']['path']);
        $this->assertSame("price: 1\n", $this->send('GET', '/content?path=shop.yml')['contents']);

        $this->assertArrayNotHasKey('error', $this->upload('shop.yml', "price: 2\n", '', ['replace' => '1']));
        $this->assertSame("price: 2\n", $this->send('GET', '/content?path=shop.yml')['contents']);
    }

    public function test_a_live_file_can_be_downloaded(): void
    {
        $this->upload('shop.jar', "PK\0jar", 'plugins');
        $this->shell()->forget();
        $url = '/admin/servers/survival/files/download?path=';
        $left = glob(sys_get_temp_dir().'/mvm-file*');

        $response = $this->get($url.'plugins/shop.jar')->assertOk()->assertDownload('shop.jar');
        $this->assertSame("PK\0jar", $response->streamedContent());
        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith("runuser -u minecraft -- sh -c '", $this->shell()->commands()[0]['command']);
        $this->assertSame([[$this->run->ssh_private_key], [$this->run->ssh_host_key]], [$this->shell()->keys(), $this->shell()->hostKeys()]);
        // World files Minecraft has open can be read, only not changed.
        $this->assertSame('level', $this->get($url.'world/level.dat')->streamedContent());

        $this->assertSame('There is no file nope.', $this->get($url.'nope')->assertOk()->json('error'));
        $this->assertStringContainsString("can't be used", $this->get($url.'../../etc/passwd')->json('error'));
        $this->shell()->failMatching('mvm-files get', 0, "ok:10\nshort");
        $this->assertStringContainsString("didn't arrive whole", $this->get($url.'plugins/shop.jar')->json('error'));
        $this->assertSame($left, glob(sys_get_temp_dir().'/mvm-file*'));
    }

    public function test_text_typed_on_the_running_server_can_go_to_the_saved_world(): void
    {
        $this->send('PUT', '/content', ['path' => 'shop.yml', 'contents' => "price: 1\n"]);
        $opened = $this->send('GET', '/content?path=shop.yml')['version'];
        $mine = ['path' => 'shop.yml', 'contents' => "price: 2\n", 'version' => $opened];
        $this->run->status = RunStatus::Stopping;
        $this->run->save();
        $this->assertTrue($this->send('PUT', '/content', $mine)['busy']);

        $this->run->status = RunStatus::Online;
        $this->run->save();
        $this->app->make(ServerLauncher::class)->requestStop($this->run, 'admin');
        $answer = $this->send('PUT', '/content', $mine);
        $this->assertStringContainsString('started or stopped since', $answer['error']);
        $this->assertSame([null, false], [$answer['run'], $answer['busy']]);

        // The stop saved the file as it was opened, so the same version fits there.
        $this->assertArrayNotHasKey('error', $this->send('PUT', '/content', [...$mine, 'run' => '']));
        $this->assertSame("price: 2\n", $this->send('GET', '/content?path=shop.yml')['contents']);
        $this->assertSame(1, ServerFileChange::query()->count());
    }

    public function test_only_while_it_is_really_online(): void
    {
        foreach ([RunStatus::Starting, RunStatus::Stopping, RunStatus::StopFailed] as $status) {
            $this->run->status = $status;
            $this->run->save();
            $this->assertStringContainsString('is busy right now', $this->send('GET', '')['error']);
        }

        $this->run->status = RunStatus::Online;
        $this->run->update_state = UpdateState::Installing;
        $this->run->save();
        $this->assertStringContainsString('is busy right now', $this->send('GET', '')['error']);
        $this->assertStringContainsString("isn't online", $this->send('POST', '/restart')['error']);
        $this->assertSame([], $this->shell()->commands());
    }

    public function test_restarting_minecraft_is_not_counted_as_a_crash(): void
    {
        $answer = $this->send('POST', '/restart');

        $this->assertArrayNotHasKey('error', $answer);
        $this->assertTrue($answer['restarting']);
        $this->assertSame([CloudInit::restartSoonCommand($this->server)], array_column($this->shell()->commands(), 'command'));
        $this->assertNotNull($this->run->refresh()->restarting_since);
        $this->assertSame(['Alex restarted Minecraft from the file manager.'], ServerRunLog::query()->where('source', 'watchdog')->where('line', 'like', '%restarted%')->pluck('line')->all());
        $guard = $this->app->make(CrashGuard::class);
        $this->assertSame(0, $guard->restartsInWindow($this->run));

        $this->assertStringContainsString('less than a minute ago', $this->send('POST', '/restart')['error']);

        // It answers again: done, and the idle countdown starts over.
        $guard->afterPing($this->run, 0);
        $this->assertFalse($this->send('GET', '')['restarting']);
        $this->assertNotNull($this->run->refresh()->recovered_at);
    }

    public function test_players_do_not_reach_it(): void
    {
        $this->actingAs(User::factory()->create());

        foreach ([['GET', ''], ['PUT', '/content'], ['POST', '/restart']] as [$method, $uri]) {
            $this->json($method, "/admin/servers/survival/files{$uri}")->assertNotFound();
        }
    }
}
