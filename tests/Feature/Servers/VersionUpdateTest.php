<?php

namespace Tests\Feature\Servers;

use App\Cloud\CloudProvider;
use App\Cloud\FakeCloudProvider;
use App\Dns\DnsProvider;
use App\Dns\FakeDnsProvider;
use App\Enums\RunStatus;
use App\Enums\UpdateState;
use App\Minecraft\FakeVersions;
use App\Minecraft\Modrinth\FakeModrinth;
use App\Minecraft\Modrinth\ModrinthSource;
use App\Minecraft\Software;
use App\Minecraft\VersionSource;
use App\Models\DnsSetting;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\Notifications\ServerAlert;
use App\Servers\CloudInit;
use App\Servers\FakeMinecraftProbe;
use App\Servers\FakeRemoteShell;
use App\Servers\MinecraftProbe;
use App\Servers\RemoteShell;
use App\Servers\ServerLauncher;
use App\Servers\WorldSync;
use App\WorldStorage\Archives;
use App\WorldStorage\WorldStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

/**
 * Safe version updates (#6115): queued for the next start or run now, saved only once the new
 * version has loaded the world, and the world from before kept to go back to.
 */
class VersionUpdateTest extends TestCase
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

    private function versions(): FakeVersions
    {
        $versions = $this->app->make(VersionSource::class);
        $this->assertInstanceOf(FakeVersions::class, $versions);

        return $versions;
    }

    private function probe(): FakeMinecraftProbe
    {
        $probe = $this->app->make(MinecraftProbe::class);
        $this->assertInstanceOf(FakeMinecraftProbe::class, $probe);

        return $probe;
    }

    /**
     * @param  list<array{name: string, sha512: string}>|null  $mods
     */
    private function addWorld(Server $server, ?array $mods = null): WorldArchive
    {
        $archives = $this->app->make(Archives::class);
        $path = $archives->newPath($server, 'save.zip');
        $this->app->make(WorldStorage::class)->disk()->put($path, 'a saved world');

        return $archives->record($server, $path, 13, hash('sha256', 'a saved world'), 'save', mods: $mods);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function serverWithWorld(array $attributes = []): Server
    {
        $server = Server::factory()->create([
            'name' => 'Survival', 'slug' => 'survival', 'software' => Software::Vanilla, 'minecraft_version' => '1.21.11', 'java_version' => 21,
            'server_type' => 'cx33', 'location' => 'fsn1', 'start_command' => 'java -Xms6400M -Xmx6400M -jar server.jar nogui',
            ...$attributes,
        ]);
        $this->addWorld($server);

        return $server->refresh();
    }

    private function send(Server $server, string $version, string $when = 'next'): TestResponse
    {
        return $this->actingAs($this->admin)->from("/admin/servers/{$server->slug}/edit")
            ->post("/admin/servers/{$server->slug}/version", ['version' => $version, 'when' => $when]);
    }

    private function start(Server $server): ServerRun
    {
        return $this->app->make(ServerLauncher::class)->start($server, null, null)->refresh();
    }

    private function boot(ServerRun $run): ServerRun
    {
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

    private function prepareScript(): string
    {
        $files = collect($this->shell()->files())->keyBy('path');

        return (string) $files['/root/.mvm/prepare.sh']['contents'];
    }

    /** @return list<string> */
    private function commandsWith(string $needle): array
    {
        return array_values(array_filter(array_column($this->shell()->commands(), 'command'), fn (string $c): bool => str_contains($c, $needle)));
    }

    private function assertStillOld(Server $server, WorldArchive $world): void
    {
        $server->refresh();
        $this->assertSame('1.21.11', $server->minecraft_version);
        $this->assertSame(21, $server->java_version);
        $this->assertNull($server->updating_to);
        $this->assertNull($server->update_java_version);
        $this->assertSame($world->id, $server->current_world_archive_id);
        $this->assertSame(1, WorldArchive::query()->count(), 'Nothing new was saved.');
        $this->assertNull($world->refresh()->pinned_at, 'The current world needs no rollback point.');
    }

    public function test_an_update_runs_on_the_next_start_and_the_stop_after_it_moves_the_server(): void
    {
        $server = $this->serverWithWorld();
        $world = $server->currentWorldArchive;
        $this->assertNotNull($world);

        $this->send($server, '26.3')->assertRedirect('/admin/servers/survival/edit')->assertSessionHasNoErrors();
        $server->refresh();
        $this->assertSame('26.3', $server->updating_to);
        $this->assertSame('1.21.11', $server->minecraft_version, 'Only a saved update moves the version.');
        $this->assertSame(21, $server->java_version);

        $run = $this->start($server);
        $this->assertSame(UpdateState::Waiting, $run->update_state);
        $cloud = $this->app->make(CloudProvider::class);
        $this->assertInstanceOf(FakeCloudProvider::class, $cloud);

        $run = $this->boot($run);
        $this->assertSame(RunStatus::Online, $run->status);
        $this->assertSame(UpdateState::Started, $run->update_state);

        // The world first, then the new jar over the old one, and players may join.
        $script = $this->prepareScript();
        $this->assertStringContainsString("echo 'Updating to Vanilla 26.3'", $script);
        $this->assertLessThan(strpos($script, "get 'https://piston-data"), strpos($script, 'cp -a "$src/." "$DIR/"'));
        $this->assertLessThan(strpos($script, 'systemctl start "$UNIT"'), strpos($script, "get 'https://piston-data"));
        $this->assertStringNotContainsString('shut iptables', $script);

        // The world from before is pinned with what a rollback needs.
        $world->refresh();
        $this->assertNotNull($world->pinned_at);
        $this->assertSame(['26.3', 'vanilla', '1.21.11', 21], [$world->pinned_for, $world->software, $world->minecraft_version, $world->java_version]);
        $this->assertSame('1.21.11', $server->refresh()->minecraft_version);

        $run = $this->stop($run);
        $this->assertSame(RunStatus::Stopped, $run->status);
        $this->assertSame(UpdateState::Saved, $run->update_state);

        $server->refresh();
        $this->assertSame('26.3', $server->minecraft_version);
        $this->assertSame(25, $server->java_version);
        $this->assertNull($server->updating_to);
        $this->assertSame($run->saved_world_archive_id, $server->current_world_archive_id);
        $this->assertNotNull($world->refresh()->pinned_at);
        Notification::assertNothingSent();

        // The next start is an ordinary one.
        $this->shell()->forget();
        $again = $this->boot($this->start($server));
        $this->assertSame(RunStatus::Online, $again->status);
        $this->assertNull($again->update_to);
        $this->assertStringNotContainsString('Updating', $this->prepareScript());
    }

    public function test_the_update_boots_on_the_java_the_new_version_needs(): void
    {
        $server = $this->serverWithWorld();
        $this->send($server, '26.3');

        $run = $this->start($server);

        $this->assertSame(25, $run->update_java_version);
        $this->assertStringContainsString('openjdk-25-jre-headless', CloudInit::for($server->refresh(), null, $run->update_java_version));
        $this->assertStringContainsString('openjdk-21-jre-headless', CloudInit::for($server));
    }

    public function test_update_now_keeps_players_out_and_stops_by_itself(): void
    {
        $server = $this->serverWithWorld(['subdomain' => 'survival']);
        $dns = new DnsSetting;
        $dns->domain = 'mc.example.com';
        $dns->zone_id = str_repeat('a', 32);
        $dns->api_token = 'token';
        $dns->save();

        $this->send($server, '26.3', 'now')->assertSessionHasNoErrors();
        $run = ServerRun::query()->sole();
        $this->assertTrue($run->maintenance);

        // The closed port doesn't matter to the app: it reads the journal.
        $this->probe()->refuse();
        $run = $this->boot($run);

        $this->assertSame(RunStatus::Stopped, $run->status);
        $this->assertSame('update', $run->stop_reason);
        $this->assertNull($run->online_at, 'Nobody was ever told it was online.');
        $this->assertSame(UpdateState::Saved, $run->update_state);
        $this->assertSame('26.3', $server->refresh()->minecraft_version);

        $script = $this->prepareScript();
        $this->assertStringContainsString("PORT=25565\n", $script);
        $shut = strpos($script, 'shut iptables');
        $this->assertNotFalse($shut);
        $this->assertLessThan(strpos($script, 'systemctl start "$UNIT"'), $shut, 'Closed before Minecraft starts.');

        $provider = $this->app->make(DnsProvider::class);
        $this->assertInstanceOf(FakeDnsProvider::class, $provider);
        $this->assertSame([], $provider->records(str_repeat('a', 32)), 'Its name never pointed at the VPS.');
    }

    public function test_an_open_port_isnt_enough_the_log_has_to_say_done(): void
    {
        $server = $this->serverWithWorld();
        $this->send($server, '26.3');
        $this->shell()->journal("2026-12-22T18:00:00 vps systemd[1]: Started minecraft-survival.service.\n2026-12-22T18:00:09 vps mvm-start[8]: [18:00:09] [Server thread/INFO]: Preparing level \"world\"\n");

        $run = $this->boot($this->start($server));
        $this->assertSame(RunStatus::Starting, $run->status);

        // Stopped now, the half-upgraded world must not be saved.
        $run = $this->stop($run);
        $this->assertSame(RunStatus::Stopped, $run->status);
        $this->assertSame([], $this->commandsWith(WorldSync::SAVE_COMMAND));
        $this->assertSame(UpdateState::Failed, $run->update_state);
        $this->assertSame('Stopped before the update to 26.3 finished.', $run->error);
        $this->assertStillOld($server, WorldArchive::query()->sole());
        Notification::assertNothingSent();
    }

    public function test_a_done_from_before_a_crash_doesnt_count(): void
    {
        $server = $this->serverWithWorld();
        $this->send($server, '26.3');
        $this->shell()->journal(FakeRemoteShell::DONE."2026-12-22T18:01:00 vps systemd[1]: Started minecraft-survival.service.\n");

        $this->assertSame(RunStatus::Starting, $this->boot($this->start($server))->status);
    }

    public function test_a_failed_download_leaves_the_old_version_and_world(): void
    {
        $server = $this->serverWithWorld();
        $this->send($server, '26.3');
        $this->shell()->failMatching(WorldSync::PREPARE_COMMAND, 24, "server.jar doesn't match the sha1 its source published: not installing it.\n");

        $run = $this->boot($this->start($server));

        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertSame(UpdateState::Failed, $run->update_state);
        $this->assertStringContainsString("doesn't match the sha1", (string) $run->error);
        $this->assertStillOld($server, WorldArchive::query()->sole());
        Notification::assertSentOnDemandTimes(ServerAlert::class, 1);

        // And it starts again as it was.
        $this->shell()->succeed();
        $this->shell()->forget();
        $this->assertSame(RunStatus::Online, $this->boot($this->start($server))->status);
        $this->assertStringNotContainsString('Updating', $this->prepareScript());
    }

    public function test_a_known_problem_in_the_log_fails_the_update_even_after_done(): void
    {
        $server = $this->serverWithWorld();
        $this->send($server, '26.3');
        $this->shell()->journal(FakeRemoteShell::DONE."2026-12-22T18:00:32 vps mvm-start[8]: java.lang.UnsupportedClassVersionError: a plugin\n");

        $run = $this->boot($this->start($server));

        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertSame('update_failed', $run->stop_reason);
        $this->assertStringContainsString('newer Java', (string) $run->error);
        $this->assertStillOld($server, WorldArchive::query()->sole());
    }

    public function test_the_boot_timeout_ends_an_update_with_one_alert(): void
    {
        $server = $this->serverWithWorld();
        $this->send($server, '26.3');
        $this->shell()->journal('');
        $run = $this->boot($this->start($server));

        $this->travel(200)->minutes();
        $this->artisan('servers:watch')->assertSuccessful();

        $this->assertSame(RunStatus::Failed, $run->refresh()->status);
        $this->assertStillOld($server, WorldArchive::query()->sole());
        Notification::assertSentOnDemandTimes(ServerAlert::class, 1);
    }

    public function test_no_room_for_a_vps_keeps_the_update_queued_but_not_update_now(): void
    {
        $server = $this->serverWithWorld();
        $cloud = $this->app->make(CloudProvider::class);
        $this->assertInstanceOf(FakeCloudProvider::class, $cloud);
        $cloud->fullIn(['fsn1']);

        $this->send($server, '26.3');
        $run = $this->start($server);
        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertNull($run->update_to, 'It never tried the update.');
        $this->assertSame('26.3', $server->refresh()->updating_to);

        $this->send($server, '26.3', 'now');
        $this->assertStillOld($server, WorldArchive::query()->sole());
    }

    public function test_update_now_that_cant_start_leaves_nothing_queued(): void
    {
        config(['minecraft.max_running' => 0]);
        $server = $this->serverWithWorld();

        $this->send($server, '26.3', 'now')->assertSessionHasErrors('version');

        $this->assertNull($server->refresh()->updating_to);
        $this->assertSame(0, ServerRun::query()->count());
    }

    public function test_a_failed_save_after_an_update_keeps_the_vps_and_the_retry_finishes_it(): void
    {
        $server = $this->serverWithWorld();
        $this->send($server, '26.3');
        $run = $this->boot($this->start($server));
        $this->shell()->failMatching(WorldSync::SAVE_COMMAND, 31, 'SHA-256 differs');

        $run = $this->stop($run);
        $this->assertSame(RunStatus::StopFailed, $run->status);
        $this->assertSame('1.21.11', $server->refresh()->minecraft_version);

        $this->shell()->succeed();
        $run = $this->stop($run);
        $this->assertSame(RunStatus::Stopped, $run->status);
        $this->assertSame('26.3', $server->refresh()->minecraft_version);
    }

    public function test_deleting_the_vps_without_saving_leaves_the_old_version(): void
    {
        $server = $this->serverWithWorld();
        $this->send($server, '26.3');
        $run = $this->boot($this->start($server));
        $this->shell()->failMatching(WorldSync::SAVE_COMMAND, 31, 'SHA-256 differs');
        $run = $this->stop($run);

        $this->app->make(ServerLauncher::class)->requestStop($run, 'admin', force: true);

        $this->assertSame(UpdateState::Failed, $run->refresh()->update_state);
        $this->assertStillOld($server, WorldArchive::query()->sole());
    }

    public function test_the_pinned_world_survives_later_saves_and_rolls_back(): void
    {
        $server = $this->serverWithWorld();
        $before = $server->currentWorldArchive;
        $this->assertNotNull($before);
        $this->send($server, '26.2');
        $this->stop($this->boot($this->start($server)));

        for ($i = 0; $i < 4; $i++) {
            $this->addWorld($server->refresh());
        }

        // The newest 3, and the pinned one.
        $this->assertSame(4, WorldArchive::query()->count());
        $this->assertTrue($this->app->make(WorldStorage::class)->disk()->exists($before->path));

        $this->actingAs($this->admin)->get('/admin/servers/survival/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('update.current', '26.2')
                ->where('update.rollback.version', '1.21.11')
                ->where('update.last.state', 'saved')
                ->where('world.archives.3.pinned_for', '26.2'));

        $this->post('/admin/servers/survival/version/rollback')->assertSessionHasNoErrors();

        $server->refresh();
        $this->assertSame(['1.21.11', 21, $before->id], [$server->minecraft_version, $server->java_version, $server->current_world_archive_id]);
        $this->assertNull($before->refresh()->pinned_at);
        $this->post('/admin/servers/survival/version/rollback')->assertSessionHasErrors('rollback');
    }

    public function test_a_second_update_replaces_the_rollback_point_but_a_failed_one_doesnt(): void
    {
        $server = $this->serverWithWorld();
        $first = $server->currentWorldArchive;
        $this->assertNotNull($first);
        $this->send($server, '26.2');
        $this->stop($this->boot($this->start($server)));
        $second = $server->refresh()->currentWorldArchive;
        $this->assertNotNull($second);

        $this->shell()->failMatching(WorldSync::PREPARE_COMMAND, 23, "Couldn't download it.");
        $this->send($server, '26.3');
        $this->boot($this->start($server));
        $this->assertNotNull($first->refresh()->pinned_at, 'Still the way back to 1.21.11.');
        $this->assertNull($second->refresh()->pinned_at);

        $this->shell()->succeed();
        $this->send($server, '26.3');
        $this->stop($this->boot($this->start($server->refresh())));
        $this->assertSame('26.3', $server->refresh()->minecraft_version);
        $this->assertNull($first->refresh()->pinned_at);
        $this->assertSame('26.2', $second->refresh()->minecraft_version);
        $this->assertNotNull($second->pinned_at);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function refusals(): array
    {
        return [
            'older' => [['minecraft_version' => '26.3'], '26.2', "can't open a world in an older version"],
            'the same' => [['minecraft_version' => '26.3'], '26.3', 'already on 26.3'],
            'unknown' => [[], '27.1', 'has no release 27.1'],
            'a custom server' => [['software' => Software::Custom, 'minecraft_version' => null], '26.3', 'Only Vanilla, Paper and Fabric'],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('refusals')]
    public function test_updates_that_make_no_sense_are_refused(array $attributes, string $version, string $why): void
    {
        $server = $this->serverWithWorld($attributes);

        $this->send($server, $version)->assertSessionHasErrors('version');

        $this->assertStringContainsString($why, session('errors')->first('version'));
        $this->assertNull($server->refresh()->updating_to);
    }

    public function test_a_server_without_a_saved_world_just_changes_its_version(): void
    {
        $server = Server::factory()->create(['slug' => 'new', 'software' => Software::Vanilla, 'minecraft_version' => '1.21.11']);

        $this->send($server, '26.3')->assertSessionHasErrors('version');
    }

    public function test_an_update_can_be_cancelled_but_not_while_it_runs(): void
    {
        $server = $this->serverWithWorld();
        $this->send($server, '26.3');
        $this->delete('/admin/servers/survival/version')->assertSessionHasNoErrors();
        $this->assertNull($server->refresh()->updating_to);

        $this->send($server, '26.3');
        $run = $this->boot($this->start($server));
        $this->delete('/admin/servers/survival/version')->assertSessionHasErrors('version');
        $this->send($server, '26.3')->assertSessionHasErrors('version');
        $this->post('/admin/servers/survival/version/rollback')->assertSessionHasErrors('rollback');
        $this->assertSame('26.3', $run->refresh()->update_to);
    }

    public function test_an_update_queued_while_the_server_runs_waits_for_the_next_start(): void
    {
        $server = $this->serverWithWorld();
        $run = $this->boot($this->start($server));

        $this->send($server, '26.3', 'now')->assertSessionHasErrors('version');
        $this->send($server, '26.3')->assertSessionHasNoErrors();
        $this->stop($run);

        $server->refresh();
        $this->assertSame(['1.21.11', '26.3'], [$server->minecraft_version, $server->updating_to]);
        $this->assertSame('26.3', $this->start($server)->update_to);
    }

    public function test_paper_offers_a_newer_build_of_the_same_version(): void
    {
        $server = Server::factory()->create(['name' => 'Survival', 'slug' => 'survival', 'software' => Software::Paper, 'minecraft_version' => '26.3', 'java_version' => 25, 'eula_accepted_at' => now()]);
        $this->stop($this->boot($this->start($server)));
        $this->assertSame(1, $server->refresh()->minecraft_build, 'The first start installed build 1.');

        $this->send($server, '26.3')->assertSessionHasErrors('version');
        $this->versions()->publishBuild(7);
        $this->get('/admin/servers/survival/edit')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('update.current_build', 1)->where('update.newest_build', 7)->where('update.build_available', true)
            ->where('update.versions', [])->where('update.latest', null));

        $this->send($server, '26.3')->assertSessionHasNoErrors();
        $this->stop($this->boot($this->start($server->refresh())));

        $this->assertSame(['26.3', 7], [$server->refresh()->minecraft_version, $server->minecraft_build]);
        $this->assertSame(1, WorldArchive::query()->whereNotNull('pinned_at')->sole()->minecraft_build);
    }

    public function test_the_form_no_longer_moves_the_version_of_a_saved_world(): void
    {
        $server = $this->serverWithWorld();
        $form = [
            'name' => 'Survival', 'slug' => 'survival', 'server_type' => 'cx33', 'location' => 'fsn1', 'software' => 'vanilla',
            'minecraft_version' => '26.3', 'idle_minutes' => '15',
        ];

        $this->actingAs($this->admin)->put('/admin/servers/survival', $form)->assertSessionHasNoErrors();
        $this->assertSame(['1.21.11', 21], [$server->refresh()->minecraft_version, $server->java_version]);

        // The page doesn't send the field at all then.
        unset($form['minecraft_version']);
        $this->put('/admin/servers/survival', $form)->assertSessionHasNoErrors();
        $this->assertSame('1.21.11', $server->refresh()->minecraft_version);

        // A waiting update is for this software.
        $this->send($server, '26.3');
        $this->put('/admin/servers/survival', [...$form, 'software' => 'paper', 'minecraft_version' => '26.3'])->assertSessionHasErrors('software');
    }

    public function test_fabric_mods_are_checked_against_the_version(): void
    {
        $server = $this->serverWithWorld(['software' => Software::Fabric]);
        $url = '/admin/servers/survival/version/mods?version=26.3';
        $this->actingAs($this->admin)->getJson($url)->assertExactJson(['checked' => false, 'mods' => []]);

        // A stop lists them.
        $this->shell()->mods(['fits.jar' => str_repeat('a', 128), 'other file.jar' => str_repeat('b', 128), "none's.jar" => str_repeat('c', 128), 'mine.jar' => str_repeat('d', 128)]);
        $this->stop($this->boot($this->start($server)));

        $this->getJson($url)->assertExactJson(['checked' => true, 'mods' => [
            ['name' => 'fits.jar', 'status' => 'ok'],
            ['name' => 'other file.jar', 'status' => 'replace'],
            ['name' => "none's.jar", 'status' => 'none'],
            ['name' => 'mine.jar', 'status' => 'unknown'],
        ]]);

        $modrinth = $this->app->make(ModrinthSource::class);
        $this->assertInstanceOf(FakeModrinth::class, $modrinth);
        $modrinth->failWith("Couldn't reach Modrinth: timeout");
        $this->getJson($url)->assertOk()->assertExactJson(['error' => "Couldn't reach Modrinth: timeout"]);
    }

    public function test_players_see_that_it_is_updating(): void
    {
        $server = $this->serverWithWorld(['visibility' => 'public']);
        $this->send($server, '26.3');
        $this->shell()->journal('');
        $this->boot($this->start($server));

        $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('servers.0.status_label', 'Updating to 26.3'));
    }

    public function test_only_admins_update_servers(): void
    {
        $server = $this->serverWithWorld();
        $player = User::factory()->create();

        $this->actingAs($player)->post('/admin/servers/survival/version', ['version' => '26.3', 'when' => 'next'])->assertNotFound();
        $this->post('/admin/servers/survival/version/rollback')->assertNotFound();
        $this->get('/admin/servers/survival/version/mods?version=26.3')->assertNotFound();
        $this->assertNull($server->refresh()->updating_to);
    }
}
