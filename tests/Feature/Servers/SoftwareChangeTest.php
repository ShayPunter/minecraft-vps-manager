<?php

namespace Tests\Feature\Servers;

use App\Cloud\CloudProvider;
use App\Cloud\FakeCloudProvider;
use App\Enums\RunStatus;
use App\Enums\UpdateState;
use App\Minecraft\FakeVersions;
use App\Minecraft\Software;
use App\Minecraft\VersionSource;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\Servers\FakeRemoteShell;
use App\Servers\RemoteShell;
use App\Servers\ServerLauncher;
use App\Servers\WorldSync;
use App\Servers\WorldVersion;
use App\WorldStorage\Archives;
use App\WorldStorage\WorldStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\Support\LevelDat;
use Tests\TestCase;
use ZipArchive;

/**
 * Other software on a server with a saved world (#6553): installed by the next start like an
 * update, never on an older version, and the page only ever says what the world runs.
 */
class SoftwareChangeTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeWorldStorage();
        Notification::fake();
        $this->admin = User::factory()->admin()->create();
    }

    private function shell(): FakeRemoteShell
    {
        $shell = $this->app->make(RemoteShell::class);
        $this->assertInstanceOf(FakeRemoteShell::class, $shell);

        return $shell;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  string|null  $level  the saved world's level.dat, null = a zip without one
     */
    private function serverWithWorld(array $attributes = [], ?string $level = null, string $world = 'world', string $source = 'save'): Server
    {
        $server = Server::factory()->create([
            'name' => 'Survival', 'slug' => 'survival', 'software' => Software::Vanilla, 'minecraft_version' => '26.2', 'java_version' => 25,
            'server_type' => 'cx33', 'location' => 'fsn1', 'start_command' => 'java -Xms6400M -Xmx6400M -jar server.jar nogui',
            ...$attributes,
        ]);
        $local = (string) tempnam(sys_get_temp_dir(), 'mvm-test');
        $zip = new ZipArchive;
        $zip->open($local, ZipArchive::OVERWRITE);
        $zip->addFromString('server.properties', "level-name={$world}\n");
        $zip->addFromString('server.jar', 'jar');

        if ($level !== null) {
            $zip->addFromString("{$world}/level.dat", $level);
        }

        $zip->close();
        $bytes = (string) file_get_contents($local);
        unlink($local);

        $archives = $this->app->make(Archives::class);
        $path = $archives->newPath($server, 'save.zip');
        $this->app->make(WorldStorage::class)->disk()->put($path, $bytes);
        $archives->record($server, $path, strlen($bytes), hash('sha256', $bytes), $source, files: ['server.properties' => "level-name={$world}\n"]);

        return $server->refresh();
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function save(array $fields): TestResponse
    {
        return $this->actingAs($this->admin)->from('/admin/servers/survival/edit')->put('/admin/servers/survival', [
            'name' => 'Survival', 'slug' => 'survival', 'server_type' => 'cx33', 'location' => 'fsn1', 'idle_minutes' => '15', ...$fields,
        ]);
    }

    private function boot(Server $server): ServerRun
    {
        $run = $this->app->make(ServerLauncher::class)->start($server, null, null)->refresh();
        $cloud = $this->app->make(CloudProvider::class);
        $this->assertInstanceOf(FakeCloudProvider::class, $cloud);
        $cloud->setStatus((int) $run->provider_server_id, 'running');
        $this->artisan('servers:watch')->assertSuccessful();

        return $run->refresh();
    }

    private function stop(ServerRun $run): ServerRun
    {
        $this->assertTrue($this->app->make(ServerLauncher::class)->requestStop($run, 'admin'));

        return $run->refresh();
    }

    private function script(string $name): string
    {
        return (string) collect($this->shell()->files())->keyBy('path')["/root/.mvm/{$name}"]['contents'];
    }

    /** @return array{0: Software, 1: string|null} */
    private function runs(Server $server): array
    {
        $server->refresh();

        return [$server->software, $server->minecraft_version];
    }

    public function test_vanilla_to_paper_on_the_same_version_is_installed_by_the_next_start(): void
    {
        $server = $this->serverWithWorld();
        $world = $server->currentWorldArchive;
        $this->assertNotNull($world);

        $this->save(['name' => 'Renamed', 'software' => 'paper', 'minecraft_version' => '26.2'])->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Saved Renamed. The next start changes it from Vanilla 26.2 to Paper 26.2, and keeps the world from before.');

        // Until a start has done it, the server is what its world runs.
        $this->assertSame([Software::Vanilla, '26.2'], $this->runs($server));
        $this->assertSame(['Renamed', '26.2', Software::Paper], [$server->name, $server->updating_to, $server->updating_software]);
        $this->get('/admin/servers/survival/edit')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('server.software', 'vanilla')->where('update.current', '26.2')->where('update.queued', 'Paper 26.2'));

        $run = $this->boot($server);
        $this->assertSame([RunStatus::Online, UpdateState::Started, Software::Paper], [$run->status, $run->update_state, $run->update_software]);
        $script = $this->script('prepare.sh');
        $this->assertStringContainsString("echo 'Updating to Paper 26.2 (build 1)'", $script);
        $this->assertStringNotContainsString("Paper's world folders", $script, 'Only when it leaves Paper.');
        $this->assertSame([Software::Vanilla, '26.2'], $this->runs($server));

        $this->assertSame(UpdateState::Saved, $this->stop($run)->update_state);
        $this->assertSame([Software::Paper, '26.2'], $this->runs($server));
        $this->assertSame([1, null, null], [$server->minecraft_build, $server->updating_to, $server->updating_software]);
        $this->assertSame(['Paper 26.2', 'vanilla', '26.2'], [$world->refresh()->pinned_for, $world->software, $world->minecraft_version]);

        // And back.
        $this->get('/admin/servers/survival/edit')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('update.last.to', 'Paper 26.2')->where('update.rollback.version', 'Vanilla 26.2')->where('update.rollback.update_to', 'Paper 26.2'));
        $this->post('/admin/servers/survival/version/rollback')->assertSessionHasNoErrors();
        $this->assertSame([Software::Vanilla, '26.2'], $this->runs($server));
        $this->assertSame($world->id, $server->current_world_archive_id);
    }

    public function test_paper_to_fabric_on_a_newer_version_gets_its_own_jar_and_world_folders(): void
    {
        $server = $this->serverWithWorld(['software' => Software::Paper, 'minecraft_version' => '1.21.11', 'java_version' => 21]);

        // The memory follows the type picked in the same save; the jar only changes with the run.
        $this->save(['software' => 'fabric', 'minecraft_version' => '26.3', 'server_type' => 'cx43'])->assertSessionHasNoErrors();
        $server->refresh();
        $this->assertSame('cx43', $server->server_type);
        $this->assertSame(21, $server->java_version);
        $this->assertStringContainsString(' -jar server.jar nogui', $server->start_command);
        $command = $server->start_command;

        $this->shell()->mods(['lithium.jar' => str_repeat('a', 128)]);
        $run = $this->boot($server);
        $script = $this->script('prepare.sh');
        $this->assertLessThan(strpos($script, 'systemctl start "$UNIT"'), strpos($script, "Paper's world folders"));
        $this->assertGreaterThan(strpos($script, 'cp -a "$src/." "$DIR/"'), strpos($script, "Paper's world folders"));

        $this->stop($run);
        $this->assertSame([Software::Fabric, '26.3'], $this->runs($server));
        $this->assertSame(25, $server->java_version);
        $this->assertSame(str_replace('server.jar', 'fabric-server-launch.jar', $command), $server->start_command);
        $this->assertStringContainsString('mvmmods', $this->script('save.sh'), 'Saved as the software it runs.');
    }

    public function test_the_vps_of_a_change_starts_the_new_softwares_jar(): void
    {
        $server = $this->serverWithWorld();
        $this->save(['software' => 'fabric', 'minecraft_version' => '26.2'])->assertSessionHasNoErrors();
        $this->boot($server->refresh());

        $cloud = $this->app->make(CloudProvider::class);
        $this->assertInstanceOf(FakeCloudProvider::class, $cloud);
        $run = ServerRun::query()->sole();
        $spec = $cloud->rawServer((int) $run->provider_server_id);
        $this->assertNotNull($spec);
        $config = json_decode(substr($spec['user_data'], strlen("#cloud-config\n")), true);
        $this->assertStringContainsString('fabric-server-launch.jar', (string) base64_decode($config['write_files'][0]['content'], true));
    }

    public function test_an_older_version_is_refused_with_the_reason(): void
    {
        $server = $this->serverWithWorld(['minecraft_version' => '26.3']);

        $this->save(['name' => 'Renamed', 'software' => 'paper', 'minecraft_version' => '26.2'])->assertSessionHasErrors('minecraft_version');

        $this->assertStringContainsString("Survival is on 26.3. Minecraft can't open a world in an older version", session('errors')->first('minecraft_version'));
        $this->assertSame([Software::Vanilla, '26.3'], $this->runs($server));
        $this->assertSame(['Survival', null], [$server->name, $server->updating_to]);
    }

    public function test_a_failed_change_leaves_the_old_software_and_world(): void
    {
        $server = $this->serverWithWorld();
        $world = $server->current_world_archive_id;
        $this->save(['software' => 'paper', 'minecraft_version' => '26.3'])->assertSessionHasNoErrors();
        $this->shell()->failMatching(WorldSync::PREPARE_COMMAND, 24, "server.jar doesn't match the sha256.\n");

        $run = $this->boot($server->refresh());

        $this->assertSame([RunStatus::Failed, UpdateState::Failed], [$run->status, $run->update_state]);
        $this->assertSame([Software::Vanilla, '26.2'], $this->runs($server));
        $this->assertSame([null, null, $world], [$server->updating_to, $server->updating_software, $server->current_world_archive_id]);
        $this->assertStringContainsString('server.jar', $server->start_command);
    }

    public function test_a_change_can_be_cancelled_and_a_pack_is_refused(): void
    {
        $server = $this->serverWithWorld();
        $this->save(['software' => 'paper', 'minecraft_version' => '26.2']);
        $this->delete('/admin/servers/survival/version')->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$server->refresh()->updating_to, $server->updating_software]);

        $this->save(['software' => 'pack_url', 'pack_url' => 'https://example.com/pack.zip', 'java_version' => 21])->assertSessionHasErrors('software');
        $this->assertSame([Software::Vanilla, '26.2'], $this->runs($server));
    }

    public function test_a_server_without_a_saved_world_still_changes_at_once(): void
    {
        $server = Server::factory()->create(['name' => 'Survival', 'slug' => 'survival', 'software' => Software::Vanilla, 'minecraft_version' => '26.3', 'server_type' => 'cx33', 'location' => 'fsn1']);

        $this->save(['software' => 'paper', 'minecraft_version' => '26.2'])->assertSessionHasNoErrors();

        $this->assertSame([Software::Paper, '26.2'], $this->runs($server));
        $this->assertNull($server->updating_to);
    }

    public function test_the_sweep_corrects_a_server_that_says_something_else_than_its_world(): void
    {
        // What the old form did (Shay's server): Paper 26.2 on the page, Vanilla 26.3 on disk.
        $server = $this->serverWithWorld(['software' => Software::Paper, 'minecraft_version' => '1.21.11', 'java_version' => 21], LevelDat::make('26.3', ['vanilla']), 'my world');
        $server->forceFill(['updating_to' => '26.2', 'update_java_version' => 25])->save();

        $this->artisan('servers:sweep')->assertSuccessful();

        $this->assertSame([Software::Vanilla, '26.3'], $this->runs($server));
        $this->assertSame([25, null], [$server->java_version, $server->updating_to], 'The waiting update would have been a step back.');
        $archive = WorldArchive::query()->sole();
        $this->assertSame('26.3', $archive->world_version);
        $this->assertNotNull($archive->version_checked_at);
    }

    public function test_a_world_two_softwares_have_run_keeps_the_servers_own(): void
    {
        $server = $this->serverWithWorld(['software' => Software::Paper], LevelDat::make('26.3', ['vanilla', 'Paper']));

        $this->app->make(WorldVersion::class)->checkSaved();

        $this->assertSame([Software::Paper, '26.3'], $this->runs($server));
    }

    public function test_worlds_it_cant_read_and_uploads_change_nothing(): void
    {
        $server = $this->serverWithWorld(level: 'not a level.dat');
        $this->app->make(WorldVersion::class)->checkSaved();
        $this->assertSame([Software::Vanilla, '26.2'], $this->runs($server));
        $this->assertNotNull(WorldArchive::query()->sole()->version_checked_at, 'Not read again on every sweep.');
        $server->delete();

        // An uploaded world's version is the admin's word (#6115).
        $server = $this->serverWithWorld(level: LevelDat::make('26.3', ['Paper']), source: 'upload');
        $this->app->make(WorldVersion::class)->checkSaved();
        $this->assertSame([Software::Vanilla, '26.2'], $this->runs($server));
    }

    public function test_while_the_versions_cant_be_looked_up_the_worlds_own_version_still_counts(): void
    {
        $server = $this->serverWithWorld(['minecraft_version' => '1.21.11'], LevelDat::make('26.3', ['vanilla']));
        $versions = $this->app->make(VersionSource::class);
        $this->assertInstanceOf(FakeVersions::class, $versions);
        $versions->failWith("Couldn't reach Mojang");

        $this->app->make(WorldVersion::class)->checkSaved();
        $this->assertSame([Software::Vanilla, '1.21.11'], $this->runs($server));
        $this->assertNull(WorldArchive::query()->sole()->version_checked_at);

        $versions->reset();
        $this->save(['software' => 'paper', 'minecraft_version' => '26.2'])->assertSessionHasErrors('minecraft_version');

        $this->travel(61)->minutes();
        $this->app->make(WorldVersion::class)->checkSaved();
        $this->assertSame([Software::Vanilla, '26.3'], $this->runs($server));
    }

    public function test_every_stop_reports_the_worlds_version(): void
    {
        $server = $this->serverWithWorld(['minecraft_version' => '26.2']);
        $this->shell()->level(LevelDat::make('26.3', ['vanilla']));

        $run = $this->stop($this->boot($server));

        $this->assertSame([Software::Vanilla, '26.3'], $this->runs($server));
        $archive = WorldArchive::query()->findOrFail($run->saved_world_archive_id);
        $this->assertSame('26.3', $archive->world_version);
        $this->assertSame($archive->id, $server->current_world_archive_id);
    }
}
