<?php

namespace Tests\Feature\WorldStorage;

use App\Enums\Visibility;
use App\Minecraft\Software;
use App\Models\DeletedWorld;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\Models\WorldStorageSetting;
use App\Servers\ServerLauncher;
use App\Servers\StartRefused;
use App\Servers\VersionUpdates;
use App\WorldStorage\Archives;
use App\WorldStorage\DeletedWorlds;
use App\WorldStorage\RangeReader;
use App\WorldStorage\WorldStorage;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;
use RuntimeException;

/**
 * Deleting a server with its saved worlds keeps the newest one for a while (#6559).
 */
class DeletedWorldsTest extends WorldStorageTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->saveSettings();
        $this->admin = User::factory()->admin()->create();
        $this->travelTo('2026-12-01 12:00:00');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function server(array $attributes = []): Server
    {
        return Server::factory()->create([
            'name' => 'Survival', 'slug' => 'survival', 'software' => Software::Paper, 'minecraft_version' => '26.2',
            'java_version' => 25, 'start_command' => 'java -jar server.jar', 'properties' => ['motd' => 'Hi'],
            'whitelist' => [['uuid' => 'u', 'name' => 'Shay']], ...$attributes,
        ]);
    }

    private function save(Server $server, string $name): WorldArchive
    {
        $path = "{$server->slug}/{$name}";
        app(WorldStorage::class)->disk()->put($path, $name);

        return app(Archives::class)->record($server, $path, strlen($name), hash('sha256', $name), 'save', null, $this->admin, ['server.properties' => 'motd=x']);
    }

    private function deleteWithWorlds(Server $server): void
    {
        $this->actingAs($this->admin)->delete("/admin/servers/{$server->slug}", ['delete_archives' => '1'])
            ->assertRedirect('/admin/servers');
        $this->assertNull($server->fresh());
    }

    public function test_the_newest_world_is_kept_for_30_days_and_older_ones_go(): void
    {
        $server = $this->server();
        $this->save($server, 'old.zip');
        $newest = $this->save($server, 'new.zip');

        $this->deleteWithWorlds($server);

        $world = DeletedWorld::query()->sole();
        $this->assertSame($newest->path, $world->path);
        $this->assertSame('2026-12-31 12:00:00', $world->delete_after->toDateTimeString());
        $this->assertFileDoesNotExist($this->storageRoot.'/survival/old.zip');
        $this->assertFileExists($this->storageRoot.'/survival/new.zip');

        $this->get('/admin/world-storage')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('deletedWorlds', 1)
            ->where('deletedWorlds.0.server_name', 'Survival')
            ->where('deletedWorlds.0.label', 'Paper 26.2')
            ->where('deletedWorlds.0.size', 7)
            ->where('deletedWorlds.0.delete_after', $world->delete_after->toIso8601String())
            ->missing('deletedWorlds.0.server'));

        Artisan::call('app:world-history', ['--names' => true]);
        $output = Artisan::output();
        $this->assertStringContainsString('survival (deleted 2026-12-01 12:00)', $output);
        $this->assertStringContainsString('survival/new.zip, goes 2026-12-31 12:00', $output);
        $this->assertSame(1, substr_count($output, 'new.zip'), 'Not listed as unknown as well.');

        $this->travelTo('2026-12-31 11:59:00');
        $this->artisan('worlds:purge-deleted')->assertSuccessful();
        $this->assertFileExists($this->storageRoot.'/survival/new.zip');

        $this->travelTo('2026-12-31 12:00:00');
        $this->artisan('worlds:purge-deleted')->assertSuccessful();
        $this->assertFileDoesNotExist($this->storageRoot.'/survival/new.zip');
        $this->assertSame(0, DeletedWorld::query()->count());
    }

    public function test_without_the_box_every_world_is_listed_and_never_goes_by_itself(): void
    {
        $server = $this->server();
        $this->save($server, 'a.zip');
        $server->forceFill(['minecraft_version' => '26.3'])->save();
        $this->save($server, 'b.zip');

        $this->actingAs($this->admin)->delete('/admin/servers/survival')->assertRedirect('/admin/servers')
            ->assertInertiaFlash('toast.message', 'Deleted Survival. Its saved worlds stay in Admin → World storage until you delete them there.');

        // One that does have a day comes first.
        $other = $this->server(['name' => 'Timed', 'slug' => 'timed']);
        $this->save($other, 'c.zip');
        $this->deleteWithWorlds($other);
        $this->get('/admin/world-storage')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('deletedWorlds', 3)
            ->where('deletedWorlds.0.server_name', 'Timed')
            ->where('deletedWorlds.1.file_name', 'b.zip')->where('deletedWorlds.1.delete_after', null)->where('deletedWorlds.1.label', 'Paper 26.3')
            ->where('deletedWorlds.2.file_name', 'a.zip')->where('deletedWorlds.2.delete_after', null)->where('deletedWorlds.2.label', 'Paper 26.2'));

        $this->travel(5)->years();
        $this->artisan('worlds:purge-deleted')->assertSuccessful();
        $this->assertSame(['survival/a.zip', 'survival/b.zip'], DeletedWorld::query()->orderBy('path')->pluck('path')->all());
        $this->assertFileExists($this->storageRoot.'/survival/a.zip');
        $this->assertFileExists($this->storageRoot.'/survival/b.zip');
        Artisan::call('app:world-history', ['--names' => true]);
        $this->assertStringContainsString('survival/a.zip, goes never', Artisan::output());

        // The older one comes back with the version it was saved on, and the other one stays.
        $this->post('/admin/world-storage/deleted/'.DeletedWorld::query()->where('path', 'survival/a.zip')->sole()->id.'/restore');
        $restored = Server::query()->sole();
        $this->assertSame(['survival', '26.2', 'survival/a.zip'], [$restored->slug, $restored->minecraft_version, $restored->currentWorldArchive?->path]);
        $this->assertSame('survival/b.zip', DeletedWorld::query()->sole()->path);

        // Until an admin says so.
        $this->delete('/admin/world-storage/deleted/'.DeletedWorld::query()->sole()->id)->assertRedirect('/admin/world-storage');
        $this->assertFileDoesNotExist($this->storageRoot.'/survival/b.zip');
        $this->assertFileExists($this->storageRoot.'/survival/a.zip');
    }

    public function test_a_start_during_the_delete_stops_the_delete(): void
    {
        $server = $this->server();
        $this->save($server, 'old.zip');
        $newest = $this->save($server, 'new.zip');

        // Someone starts it after the first check, while the older worlds are being removed.
        $this->app->bind(DeletedWorlds::class, fn ($app) => new class($app->make(WorldStorage::class), $app->make(Archives::class), $app->make(VersionUpdates::class)) extends DeletedWorlds
        {
            public function worthKeeping(Server $server): Collection
            {
                app(ServerLauncher::class)->start($server, null, null);

                return parent::worthKeeping($server);
            }
        });

        $this->actingAs($this->admin)->delete('/admin/servers/survival', ['delete_archives' => '1'])
            ->assertInertiaFlash('toast.message', 'Stop Survival before deleting it.');

        $this->assertNotNull($server->fresh());
        $this->assertTrue($server->activeRun()->exists());
        $this->assertNotNull($newest->fresh());
        $this->assertSame(0, DeletedWorld::query()->count());
    }

    public function test_a_save_made_during_the_delete_is_kept_too(): void
    {
        $server = $this->server();
        $this->save($server, 'new.zip');

        $this->app->bind(Archives::class, fn ($app) => new class($app->make(WorldStorage::class), $app->make(RangeReader::class), $app->make(Repository::class)) extends Archives
        {
            public function deleteAllBut(Server $server, array $keep): array
            {
                $failed = parent::deleteAllBut($server, $keep);
                app(WorldStorage::class)->disk()->put('survival/newer.zip', 'newer');
                $this->record($server, 'survival/newer.zip', 5, hash('sha256', 'newer'), 'save', null, null, []);

                return $failed;
            }
        });

        $this->deleteWithWorlds($server);

        $this->assertEqualsCanonicalizing(['survival/new.zip', 'survival/newer.zip'], DeletedWorld::query()->pluck('path')->all());
    }

    public function test_a_server_deleted_meanwhile_isnt_started(): void
    {
        $server = $this->server(['eula_accepted_at' => now()]);
        Server::query()->whereKey($server->id)->delete();

        try {
            app(ServerLauncher::class)->start($server, $this->admin, null);
            $this->fail('Expected a refusal.');
        } catch (StartRefused $e) {
            $this->assertSame("Survival was just deleted, so it can't be started.", $e->getMessage());
        }

        $this->assertSame(0, ServerRun::query()->count());
    }

    public function test_a_server_without_a_world_leaves_nothing_to_list(): void
    {
        $this->server();

        $this->actingAs($this->admin)->delete('/admin/servers/survival')->assertInertiaFlash('toast.message', 'Deleted Survival.');

        $this->assertSame(0, DeletedWorld::query()->count());
    }

    public function test_nothing_goes_when_an_older_world_cant_be_removed(): void
    {
        $server = $this->server();
        $this->save($server, 'old.zip');
        $newest = $this->save($server, 'new.zip');
        WorldStorageSetting::query()->delete();

        $this->actingAs($this->admin)->from('/admin/servers')->delete('/admin/servers/survival', ['delete_archives' => '1'])
            ->assertRedirect('/admin/servers');

        $this->assertSame($newest->id, $server->fresh()?->current_world_archive_id);
        $this->assertSame(0, DeletedWorld::query()->count());
    }

    public function test_a_world_comes_back_as_a_new_server_with_its_settings(): void
    {
        $server = $this->server(['visibility' => Visibility::Link, 'subdomain' => 'play', 'wake_on_join' => true]);
        $server->eula_accepted_at = now();
        $server->eula_accepted_by = $this->admin->id;
        $server->minecraft_build = 12;
        $server->save();
        $token = $server->share_token;
        $archive = $this->save($server, 'new.zip');
        $this->deleteWithWorlds($server);
        $this->travel(3)->days();

        $this->post('/admin/world-storage/deleted/'.DeletedWorld::query()->sole()->id.'/restore')
            ->assertRedirect('/admin/servers/survival/edit');

        $restored = Server::query()->sole();
        $this->assertSame('Survival', $restored->name);
        $this->assertSame(Software::Paper, $restored->software);
        $this->assertSame('26.2', $restored->minecraft_version);
        $this->assertSame(12, $restored->minecraft_build);
        $this->assertSame(['motd' => 'Hi'], $restored->properties);
        $this->assertSame('Shay', $restored->whitelist[0]['name'] ?? null);
        $this->assertSame('play', $restored->subdomain);
        $this->assertTrue($restored->wake_on_join);
        $this->assertSame('2026-12-01 12:00:00', $restored->eula_accepted_at?->toDateTimeString());
        $this->assertNotNull($restored->share_token);
        $this->assertNotSame($token, $restored->share_token);

        $world = $restored->currentWorldArchive;
        $this->assertNotNull($world);
        $this->assertSame($archive->path, $world->path);
        $this->assertSame($archive->sha256, $world->sha256);
        $this->assertSame('save', $world->source);
        $this->assertSame(['server.properties' => 'motd=x'], $world->files);
        $this->assertSame('2026-12-01 12:00:00', $world->created_at?->toDateTimeString());
        $this->assertSame(0, DeletedWorld::query()->count());

        // Its time as a deleted world is over: nothing removes it.
        $this->travel(60)->days();
        $this->artisan('worlds:purge-deleted')->assertSuccessful();
        $this->assertFileExists($this->storageRoot.'/survival/new.zip');
        $this->get('/admin/servers/survival/edit')->assertOk();
    }

    public function test_a_taken_slug_and_address_dont_stop_a_restore(): void
    {
        $slug = str_repeat('a', 40);
        $server = $this->server(['slug' => $slug, 'subdomain' => 'play', 'wake_on_join' => true]);
        $this->save($server, 'new.zip');
        $this->deleteWithWorlds($server);
        $this->admin->delete();
        $this->admin = User::factory()->admin()->create();
        Server::factory()->create(['slug' => $slug, 'subdomain' => 'play']);

        $this->actingAs($this->admin)->post('/admin/world-storage/deleted/'.DeletedWorld::query()->sole()->id.'/restore');

        $restored = Server::query()->where('name', 'Survival')->sole();
        $this->assertSame(str_repeat('a', 38).'-2', $restored->slug);
        $this->assertNull($restored->subdomain);
        $this->assertFalse($restored->wake_on_join);
        $this->assertNull($restored->currentWorldArchive?->uploaded_by);
    }

    public function test_worlds_from_before_a_start_over_are_kept_too_with_their_software(): void
    {
        $server = $this->server();
        $before = $this->save($server, 'before.zip');
        $before->pinned_at = now();
        $before->pinned_for = 'Vanilla 26.3';
        $before->settings = ['software' => 'paper', 'minecraft_version' => '26.2', 'java_version' => 25, 'label' => 'Paper 26.2'];
        $before->save();
        $server->software = Software::Vanilla;
        $server->minecraft_version = '26.3';
        $server->save();
        $this->save($server, 'after.zip');

        $this->deleteWithWorlds($server);

        $this->assertSame(['survival/after.zip' => 'Vanilla 26.3', 'survival/before.zip' => 'Paper 26.2'], DeletedWorld::query()->orderBy('path')->pluck('label', 'path')->all());

        $this->post('/admin/world-storage/deleted/'.DeletedWorld::query()->where('path', 'survival/before.zip')->sole()->id.'/restore');
        $restored = Server::query()->sole();
        $this->assertSame(Software::Paper, $restored->software);
        $this->assertSame('26.2', $restored->minecraft_version);
        $this->assertSame('survival/before.zip', $restored->currentWorldArchive?->path);
        $this->assertSame(1, DeletedWorld::query()->count());
    }

    public function test_a_world_can_be_downloaded_and_deleted_now(): void
    {
        $server = $this->server();
        $this->save($server, 'new.zip');
        $this->deleteWithWorlds($server);
        $url = '/admin/world-storage/deleted/'.DeletedWorld::query()->sole()->id;

        $this->assertSame('new.zip', $this->get($url)->assertDownload('new.zip')->streamedContent());

        $this->delete($url)->assertRedirect('/admin/world-storage');
        $this->assertFileDoesNotExist($this->storageRoot.'/survival/new.zip');
        $this->assertSame(0, DeletedWorld::query()->count());
        $this->delete($url)->assertNotFound();
    }

    public function test_a_missing_file_isnt_restored_and_storage_trouble_loses_no_row(): void
    {
        $server = $this->server();
        $this->save($server, 'new.zip');
        $this->deleteWithWorlds($server);
        $world = DeletedWorld::query()->sole();
        $url = "/admin/world-storage/deleted/{$world->id}";

        WorldStorageSetting::query()->delete();
        $this->delete($url)->assertRedirect('/admin/world-storage');
        $this->post("{$url}/restore")->assertRedirect('/admin/world-storage');
        $this->travel(31)->days();
        $this->artisan('worlds:purge-deleted')->assertSuccessful();
        $this->assertSame(1, DeletedWorld::query()->count());

        $this->saveSettings();
        app(WorldStorage::class)->disk()->put($world->path, 'other size');
        $this->post("{$url}/restore")->assertRedirect('/admin/world-storage');
        app(WorldStorage::class)->disk()->delete($world->path);
        $this->post("{$url}/restore")->assertRedirect('/admin/world-storage');
        $this->assertSame(0, Server::query()->count());
        $this->assertSame(1, DeletedWorld::query()->count());

    }

    public function test_a_restore_and_a_purge_dont_run_at_once(): void
    {
        $server = $this->server();
        $this->save($server, 'new.zip');
        $this->deleteWithWorlds($server);
        $world = DeletedWorld::query()->sole();
        $lock = Cache::lock("mvm:deleted-world:{$world->id}", 60);
        $this->assertTrue($lock->get());

        try {
            app(DeletedWorlds::class)->delete($world);
            $this->fail('Expected a refusal.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('right now', $e->getMessage());
        }

        $this->assertFileExists($this->storageRoot.'/survival/new.zip');
    }

    public function test_a_new_server_with_the_same_slug_cant_import_a_kept_world(): void
    {
        $server = $this->server();
        $this->save($server, 'import/big.zip');
        $this->deleteWithWorlds($server);
        $again = $this->server();

        $this->assertSame([], app(Archives::class)->waitingImports($again));
        $this->expectException(RuntimeException::class);
        app(Archives::class)->adoptImport($again, 'big.zip', $this->admin);
    }

    public function test_players_and_guests_cant_reach_them(): void
    {
        $server = $this->server();
        $this->save($server, 'new.zip');
        $this->deleteWithWorlds($server);
        $url = '/admin/world-storage/deleted/'.DeletedWorld::query()->sole()->id;

        $this->actingAs(User::factory()->create());
        $this->get($url)->assertNotFound();
        $this->post("{$url}/restore")->assertNotFound();
        $this->delete($url)->assertNotFound();
        $this->app['auth']->logout();
        $this->get($url)->assertRedirect('/login');
        $this->assertSame(1, DeletedWorld::query()->count());
    }
}
