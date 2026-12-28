<?php

namespace Tests\Feature\Servers;

use App\Cloud\CloudProvider;
use App\Cloud\FakeCloudProvider;
use App\Enums\RunStatus;
use App\Enums\UpdateState;
use App\Minecraft\Software;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\Notifications\ServerAlert;
use App\Servers\FakeRemoteShell;
use App\Servers\FileManager;
use App\Servers\LiveFiles;
use App\Servers\PackUpdates;
use App\Servers\RemoteShell;
use App\Servers\ServerLauncher;
use App\Servers\WorldSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

/**
 * Safe modpack updates (#7095): the new pack goes under the saved world, the server moves to it
 * only once that is saved, and the old pack and world stay to go back to.
 */
class PackUpdateTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    private const OLD = 'https://mediafilez.forgecdn.net/files/7012/345/ServerFiles-8.6.zip';

    private const NEW = 'https://mediafilez.forgecdn.net/files/7099/111/ServerFiles-8.7.zip';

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

    /** @param  array<string, mixed>  $attributes */
    private function packServer(array $attributes = []): Server
    {
        $server = Server::factory()->create([
            'name' => 'ATM', 'slug' => 'atm', 'software' => Software::PackUrl, 'pack_url' => self::OLD, 'java_version' => 21,
            'heap_mb' => 6400, 'start_command' => 'sh mvm-launch.sh', 'eula_accepted_at' => now(), ...$attributes,
        ]);
        $this->stop($this->boot($this->start($server)));
        $this->shell()->forget();

        return $server->refresh();
    }

    private function cobble(): Server
    {
        return $this->packServer(['software' => Software::Modrinth, 'pack_url' => null, 'modrinth_project_id' => 'AAAAAAAA', 'modrinth_version_id' => 'AAAAAAA1', 'modrinth_title' => 'Cobble Pack', 'minecraft_version' => '1.21.11']);
    }

    /** @param  array<string, mixed>  $data */
    private function send(array $data, string $when = 'next'): TestResponse
    {
        return $this->actingAs($this->admin)->from('/admin/servers/atm/edit')->post('/admin/servers/atm/pack', [...$data, 'when' => $when]);
    }

    private function sendUrl(string $url = self::NEW, int $java = 25, string $when = 'next'): TestResponse
    {
        return $this->send(['update_pack_url' => $url, 'update_java_version' => $java], $when);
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

    /** @return array<string, string> */
    private function files(): array
    {
        return collect($this->shell()->files())->mapWithKeys(fn (array $f): array => [$f['path'] => (string) $f['contents']])->all();
    }

    public function test_a_new_link_is_installed_under_the_world_and_saved_by_the_next_stop(): void
    {
        $server = $this->packServer(['pack_sha256' => str_repeat('a', 64)]);
        $world = $server->currentWorldArchive;
        $this->assertNotNull($world);

        $this->send(['update_pack_url' => self::NEW, 'update_java_version' => 25, 'update_pack_sha256' => ' '.str_repeat('B', 64).' '])->assertSessionHasNoErrors();
        $server->refresh();
        $this->assertSame('ServerFiles-8.7.zip', $server->updating_to);
        $this->assertSame(str_repeat('a', 64), $server->pack_sha256);
        $this->assertSame([self::OLD, 21], [$server->pack_url, $server->java_version], 'Only a saved update moves the pack.');

        $run = $this->boot($this->start($server));
        $this->assertSame([RunStatus::Online, UpdateState::Started, 25], [$run->status, $run->update_state, $run->update_java_version]);

        // The world is unpacked and set aside, the pack installed, then the world comes back.
        $script = $this->files()['/root/.mvm/prepare.sh'];
        $order = ['check_zip "$M/work/world.zip"', 'mv "$DIR" "$OLD"', "U='".self::NEW."'", '> "$DIR/mvm-launch.sh"', 'carry "$level"', 'rm -rf "$OLD"', 'systemctl start "$UNIT"'];
        $places = array_map(fn (string $needle): int => (int) strpos($script, $needle), $order);
        $sorted = $places;
        sort($sorted);
        $this->assertNotContains(0, $places);
        $this->assertSame($sorted, $places);
        $this->assertStringNotContainsString(self::OLD, $script);
        $this->assertStringContainsString("WANT='".str_repeat('b', 64)."'", $script);

        $world->refresh();
        $this->assertTrue($world->isBeforePackUpdate());
        $this->assertSame('ServerFiles-8.7.zip', $world->pinned_for);
        $this->assertSame(self::OLD, $server->refresh()->pack_url);

        $run = $this->stop($run);
        $this->assertSame([RunStatus::Stopped, UpdateState::Saved], [$run->status, $run->update_state]);
        $server->refresh();
        $this->assertSame([self::NEW, 25, null, null], [$server->pack_url, $server->java_version, $server->updating_to, $server->updating_pack]);
        $this->assertSame($run->saved_world_archive_id, $server->current_world_archive_id);
        $this->assertSame(self::NEW, $server->currentWorldArchive?->settings['pack_url'] ?? null, 'The new world is noted with the new pack.');
        $this->assertSame(str_repeat('b', 64), $server->pack_sha256);
        Notification::assertNothingSent();

        // One click back, to the pack, its Java and its world.
        $this->get('/admin/servers/atm/edit')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('packUpdate.current', 'ServerFiles-8.7.zip')
            ->where('packUpdate.last.state', 'saved')
            ->where('rollback.version', 'ServerFiles-8.6.zip')
            ->where('rollback.update_to', 'ServerFiles-8.7.zip')
            ->where('rollback.start_over', false));
        $this->post('/admin/servers/atm/version/rollback')->assertSessionHasNoErrors();
        $server->refresh();
        $this->assertSame([self::OLD, 21, $world->id], [$server->pack_url, $server->java_version, $server->current_world_archive_id]);
        $this->assertNull($world->refresh()->pinned_at);
        $this->assertSame(str_repeat('a', 64), $server->pack_sha256, 'The old pack keeps its own hash.');

        $this->shell()->forget();
        $this->boot($this->start($server));
        $this->assertStringNotContainsString('Updating to', $this->files()['/root/.mvm/prepare.sh']);
    }

    public function test_a_modrinth_pack_moves_to_a_newer_version_with_its_minecraft_and_java(): void
    {
        $server = $this->cobble();
        $this->actingAs($this->admin)->get('/admin/servers/atm/edit')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('packUpdate.current', 'Cobble Pack 1.0.0')
            ->where('packUpdate.versions', [['id' => 'AAAAAAA2', 'label' => '2.0.0 · Minecraft 26.3']]));

        $this->send(['update_modrinth_version' => 'BBBBBBB5'])->assertSessionHasErrors(['version' => 'Pick a newer version of the modpack from the list.']);
        $this->send(['update_modrinth_version' => 'AAAAAAA1'])->assertSessionHasErrors('version');
        $this->send(['update_modrinth_version' => 'AAAAAAA2'])->assertSessionHasNoErrors();

        $run = $this->boot($this->start($server->refresh()));
        $files = $this->files();
        $this->assertStringContainsString("echo 'Updating to Cobble Pack (Fabric 0.20.1, Minecraft 26.3)'", $files['/root/.mvm/prepare.sh']);
        $this->assertStringContainsString('mods/lithium-0.15.0.jar', $files['/root/.mvm/mrfiles']);
        $this->stop($run);

        $server->refresh();
        $this->assertSame(['AAAAAAA2', '26.3', 25, 'AAAAAAAA'], [$server->modrinth_version_id, $server->minecraft_version, $server->java_version, $server->modrinth_project_id]);

        // Nothing newer; and back again.
        $this->get('/admin/servers/atm/edit')->assertInertia(fn (AssertableInertia $page) => $page->where('packUpdate.versions', [])->where('rollback.version', 'Cobble Pack 1.0.0'));
        $this->post('/admin/servers/atm/version/rollback')->assertSessionHasNoErrors();
        $server->refresh();
        $this->assertSame(['AAAAAAA1', '1.21.11', 21], [$server->modrinth_version_id, $server->minecraft_version, $server->java_version]);
    }

    public function test_update_now_keeps_players_out_and_stops_by_itself(): void
    {
        $server = $this->packServer();

        $this->sendUrl(when: 'now')->assertSessionHasNoErrors();
        $run = $this->boot(ServerRun::query()->latest('id')->firstOrFail());

        $this->assertSame([RunStatus::Stopped, 'update', UpdateState::Saved], [$run->status, $run->stop_reason, $run->update_state]);
        $this->assertStringContainsString('shut iptables', $this->files()['/root/.mvm/prepare.sh']);
        $this->assertSame(self::NEW, $server->refresh()->pack_url);
    }

    public function test_a_failed_update_leaves_the_old_pack_world_and_settings(): void
    {
        $server = $this->packServer();
        $server->forceFill(['run_sh' => "NEOFORGE_VERSION=21.1.1\n", 'edited_files' => ['config/a.toml']])->save();
        $world = $server->currentWorldArchive;
        $this->assertNotNull($world);
        $count = WorldArchive::query()->count();
        $this->sendUrl();
        $this->shell()->failMatching(WorldSync::PREPARE_COMMAND, 26, "Couldn't find how to start this pack\n");

        $run = $this->boot($this->start($server->refresh()));

        $this->assertSame([RunStatus::Failed, UpdateState::Failed], [$run->status, $run->update_state]);
        $server->refresh();
        $this->assertSame([self::OLD, 21, $world->id, null, null], [$server->pack_url, $server->java_version, $server->current_world_archive_id, $server->updating_to, $server->updating_pack]);
        $this->assertSame([['config/a.toml'], "NEOFORGE_VERSION=21.1.1\n"], [$server->edited_files, $server->run_sh]);
        $this->assertNull($world->refresh()->pinned_at);
        $this->assertSame($count, WorldArchive::query()->count());
        Notification::assertSentOnDemand(ServerAlert::class, fn (ServerAlert $alert): bool => str_contains(json_encode($alert, JSON_THROW_ON_ERROR).serialize($alert), 'still on ServerFiles-8.6.zip'));
    }

    public function test_an_update_stopped_after_done_without_saving_keeps_the_list_of_changes(): void
    {
        $server = $this->packServer();
        $server->forceFill(['edited_files' => ['config/a.toml']])->save();
        $this->sendUrl();
        $run = $this->boot($this->start($server->refresh()));
        $this->assertNull($server->refresh()->edited_files, 'The new pack\'s folder has none.');
        $this->shell()->failMatching(WorldSync::SAVE_COMMAND, 31, 'SHA-256 differs');
        $run = $this->stop($run);
        $this->assertSame(RunStatus::StopFailed, $run->status);

        $this->app->make(ServerLauncher::class)->requestStop($run, 'admin', force: true);

        $this->assertSame([['config/a.toml'], self::OLD], [$server->refresh()->edited_files, $server->pack_url]);
    }

    public function test_the_admins_changes_are_listed_and_the_old_start_files_dont_come_along(): void
    {
        $server = $this->packServer();
        $manager = $this->app->make(FileManager::class);
        $manager->write($server, $this->admin, 'config/create.toml', 'a=1', '');
        $manager->write($server, $this->admin, 'world/datapacks/notes.txt', 'mine', '');
        // One start and stop puts them in the folder; then one on the running server.
        $run = $this->boot($this->start($server->refresh()));
        $this->app->make(LiveFiles::class)->write($run, $this->admin, 'config/live.toml', 'b=2', '');
        $this->stop($run);
        $server->refresh();
        $manager->write($server, $this->admin, 'kubejs/new.js', 'c', '');
        $server->forceFill(['run_sh' => "NEOFORGE_VERSION=21.1.1\n", 'user_jvm_args' => "-Xmx4G\n"])->save();

        $lost = ['config/create.toml', 'config/live.toml', 'kubejs/new.js', 'run.sh', 'user_jvm_args.txt'];
        $this->actingAs($this->admin)->get('/admin/servers/atm/edit')->assertInertia(fn (AssertableInertia $page) => $page->where('packUpdate.lost', $lost)->where('packUpdate.replaced', []));

        $this->sendUrl();
        $this->shell()->forget();
        $run = $this->boot($this->start($server->refresh()));
        $this->assertArrayNotHasKey('/root/.mvm/files/run.sh', $this->files());
        $this->assertArrayNotHasKey('/root/.mvm/files/user_jvm_args.txt', $this->files());
        $this->stop($run);

        $server->refresh();
        $this->assertSame([null, null, null], [$server->run_sh, $server->user_jvm_args, $server->edited_files]);
        $this->get('/admin/servers/atm/edit')->assertInertia(fn (AssertableInertia $page) => $page->where('packUpdate.lost', [])->where('packUpdate.replaced', $lost));

        $this->post('/admin/servers/atm/version/rollback')->assertSessionHasNoErrors();
        $server->refresh();
        $this->assertSame(["NEOFORGE_VERSION=21.1.1\n", "-Xmx4G\n", $lost], [$server->run_sh, $server->user_jvm_args, $server->edited_files]);
    }

    public function test_the_form_refuses_another_pack_on_a_saved_world_and_says_why(): void
    {
        $server = $this->packServer();
        $form = ['name' => 'ATM', 'slug' => 'atm', 'server_type' => 'cx33', 'location' => 'fsn1', 'software' => 'pack_url', 'java_version' => '21', 'idle_minutes' => '15', 'eula' => '1'];
        $this->actingAs($this->admin);

        $this->put('/admin/servers/atm', [...$form, 'pack_url' => self::NEW])->assertSessionHasErrors('pack_url');
        $this->assertStringContainsString('Use Update below', session('errors')->first('pack_url'));
        $this->put('/admin/servers/atm', [...$form, 'software' => 'vanilla', 'minecraft_version' => '26.3'])->assertSessionHasErrors('software');
        $this->put('/admin/servers/atm', [...$form, 'software' => 'modrinth', 'modrinth_project_id' => 'AAAAAAAA', 'modrinth_version_id' => 'AAAAAAA2'])->assertSessionHasErrors('software');
        $this->assertSame(self::OLD, $server->refresh()->pack_url);

        // The page leaves the locked field out; everything else still saves.
        $this->put('/admin/servers/atm', [...$form, 'name' => 'ATM 10', 'java_version' => '25'])->assertSessionHasNoErrors();
        $this->assertSame(['ATM 10', self::OLD, 25], [$server->refresh()->name, $server->pack_url, $server->java_version]);

        // Starting over takes any pack.
        $this->put('/admin/servers/atm', [...$form, 'pack_url' => self::NEW, 'start_over' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([self::NEW, null], [$server->refresh()->pack_url, $server->current_world_archive_id]);
    }

    public function test_the_form_keeps_a_modrinth_pack_it_isnt_sent(): void
    {
        $server = $this->cobble();
        $form = ['name' => 'Cobble', 'slug' => 'atm', 'server_type' => 'cx33', 'location' => 'fsn1', 'software' => 'modrinth', 'idle_minutes' => '15', 'eula' => '1'];

        $this->actingAs($this->admin)->put('/admin/servers/atm', $form)->assertSessionHasNoErrors();
        $this->assertSame(['Cobble', 'AAAAAAA1', '1.21.11'], [$server->refresh()->name, $server->modrinth_version_id, $server->minecraft_version]);
        $this->put('/admin/servers/atm', [...$form, 'modrinth_project_id' => 'AAAAAAAA', 'modrinth_version_id' => 'AAAAAAA2'])->assertSessionHasErrors('modrinth_version_id');
    }

    public function test_a_link_the_old_form_stored_without_installing_it_can_still_be_used(): void
    {
        $server = $this->packServer();
        $server->forceFill(['pack_url' => self::NEW])->save();

        $this->actingAs($this->admin)->get('/admin/servers/atm/edit')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('packUpdate.current', 'ServerFiles-8.6.zip')->where('server.pack_url', self::OLD));
        $this->sendUrl()->assertSessionHasNoErrors();
        $this->stop($this->boot($this->start($server->refresh())));
        $this->post('/admin/servers/atm/version/rollback')->assertSessionHasNoErrors();

        $this->assertSame(self::OLD, $server->refresh()->pack_url);
    }

    public function test_a_new_link_has_no_old_hash_and_a_wrong_one_is_refused(): void
    {
        $server = $this->packServer(['pack_sha256' => str_repeat('a', 64)]);

        $this->send(['update_pack_url' => self::NEW, 'update_java_version' => 25, 'update_pack_sha256' => 'abc'])->assertSessionHasErrors('version');
        $this->sendUrl()->assertSessionHasNoErrors();
        $this->boot($this->start($server->refresh()));

        $this->assertStringContainsString("WANT=''", $this->files()['/root/.mvm/prepare.sh']);
    }

    public function test_updates_that_make_no_sense_are_refused(): void
    {
        $server = $this->packServer();
        $this->sendUrl('http://example.com/pack.zip')->assertSessionHasErrors('version');
        $this->sendUrl("https://example.com/a';reboot;'.zip")->assertSessionHasErrors('version');
        $this->sendUrl(self::NEW, 9)->assertSessionHasErrors(['version' => 'Pick a Java version from the list.']);
        $this->assertNull($server->refresh()->updating_to);

        // Cancelled, and not while one runs.
        $this->sendUrl();
        $this->delete('/admin/servers/atm/version')->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$server->refresh()->updating_to, $server->updating_pack]);
        $this->sendUrl();
        $run = $this->boot($this->start($server->refresh()));
        $this->sendUrl()->assertSessionHasErrors('version');
        $this->stop($run);

        $server->forceFill(['current_world_archive_id' => null])->save();
        $this->sendUrl()->assertSessionHasErrors('version');
        $server->forceFill(['software' => Software::Vanilla])->save();
        $this->sendUrl()->assertSessionHasErrors('version');

        $this->actingAs(User::factory()->create())->post('/admin/servers/atm/pack', ['when' => 'next'])->assertNotFound();
    }

    public function test_a_second_update_replaces_the_way_back(): void
    {
        $server = $this->packServer();
        $first = $server->current_world_archive_id;
        $this->sendUrl();
        $this->stop($this->boot($this->start($server->refresh())));
        $this->sendUrl('https://example.com/ServerFiles-8.8.zip');
        $this->stop($this->boot($this->start($server->refresh())));

        $pinned = WorldArchive::query()->whereNotNull('pinned_at')->sole();
        $this->assertNotSame($first, $pinned->id);
        $this->assertSame('ServerFiles-8.7.zip', $pinned->settings['label'] ?? null);
    }

    public function test_an_update_gets_the_time_of_a_pack_install(): void
    {
        $server = $this->packServer();
        $this->sendUrl();
        $this->shell()->journal('');
        $run = $this->boot($this->start($server->refresh()));

        $this->travel(50)->minutes();
        $this->artisan('servers:watch')->assertSuccessful();
        $this->assertSame(RunStatus::Starting, $run->refresh()->status);
        $this->travel(20)->minutes();
        $this->artisan('servers:watch')->assertSuccessful();
        $this->assertSame(RunStatus::Failed, $run->refresh()->status);
    }

    public function test_a_link_is_named_after_its_file(): void
    {
        $this->assertSame('ServerFiles-8.7.zip', PackUpdates::urlLabel(self::NEW));
        $this->assertSame('All the Mods 10.zip', PackUpdates::urlLabel('https://example.com/a/All%20the%20Mods%2010.zip?x=1'));
        $this->assertSame('example.com', PackUpdates::urlLabel('https://example.com/'));
        $this->assertSame(40, mb_strlen(PackUpdates::urlLabel('https://example.com/'.str_repeat('a', 90))));
    }
}
