<?php

namespace Tests\Feature\WorldStorage;

use App\Enums\RunStatus;
use App\Minecraft\Software;
use App\Models\DeletedWorld;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\Models\WorldStorageSetting;
use App\Servers\UpdateRefused;
use App\Servers\VersionUpdates;
use App\WorldStorage\Archives;
use App\WorldStorage\WorldStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

/**
 * A wrong upload never costs a played world (#6731): the one it replaces is kept, with the
 * software it ran on, and an admin switches back to it.
 */
class SwitchWorldTest extends WorldStorageTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $this->saveSettings();
    }

    private function server(array $attributes = []): Server
    {
        return Server::factory()->create(['name' => 'Survival', 'slug' => 'survival', 'software' => Software::Vanilla, 'minecraft_version' => '26.3', 'java_version' => 25, ...$attributes]);
    }

    /** What a stop does: the file on storage, then the row. */
    private function saved(Server $server, string $bytes = 'played'): WorldArchive
    {
        $archives = app(Archives::class);
        $path = $archives->newPath($server, 'save.zip');
        app(WorldStorage::class)->disk()->put($path, $bytes);

        return $archives->record($server, $path, strlen($bytes), hash('sha256', $bytes), 'save');
    }

    /** @param array<string, string> $entries */
    private function upload(array $entries = ['cat.jpg' => 'meow']): WorldArchive
    {
        $this->actingAs($this->admin)
            ->post('/admin/servers/survival/world', ['archive' => new UploadedFile($this->makeZip($entries), 'photos.zip', 'application/zip', null, true)])
            ->assertSessionHasNoErrors();

        return WorldArchive::query()->latest('id')->firstOrFail();
    }

    private function useWorld(WorldArchive $archive): TestResponse
    {
        return $this->actingAs($this->admin)->post("/admin/servers/survival/world/{$archive->id}/use");
    }

    private function onStorage(WorldArchive $archive): bool
    {
        return app(WorldStorage::class)->disk()->exists($archive->path);
    }

    public function test_a_replaced_world_outlives_later_uploads_and_saves_and_can_be_used_again(): void
    {
        $server = $this->server(['run_sh' => "old\n"]);
        $played = $this->saved($server);
        $wrong = $this->upload();
        $this->assertSame($wrong->id, $server->refresh()->current_world_archive_id);

        // The wrong world is played on something else for a while.
        $server->forceFill(['software' => Software::Paper, 'minecraft_version' => '26.4', 'run_sh' => null])->save();

        for ($i = 0; $i < 5; $i++) {
            $latest = $this->saved($server->refresh(), "wrong {$i}");
        }

        $this->assertTrue($this->onStorage($played));
        $this->assertTrue($played->refresh()->wasReplaced());
        $this->get('/admin/servers/survival/edit')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('world.archives', 4)
            ->where('world.archives.3.id', $played->id)
            ->where('world.archives.3.replaced', true)
            ->where('world.archives.3.start_over', false)
            ->where('world.archives.3.software', 'Vanilla 26.3')
            // It isn't a version update's way back.
            ->where('rollback', null));

        $this->useWorld($played)->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', "Survival starts with {$played->fileName()} next time, on Vanilla 26.3. The world from before is kept.");

        $server->refresh();
        $this->assertSame([$played->id, Software::Vanilla, '26.3', "old\n"], [$server->current_world_archive_id, $server->software, $server->minecraft_version, $server->run_sh]);
        $this->assertNull($played->refresh()->pinned_at);

        // And back again: nothing was lost on the way.
        $this->assertTrue($latest->refresh()->wasReplaced());
        $this->useWorld($latest)->assertSessionHasNoErrors();
        $this->assertSame([$latest->id, Software::Paper, '26.4'], [$server->refresh()->current_world_archive_id, $server->software, $server->minecraft_version]);
        $this->assertTrue($played->refresh()->wasReplaced());
    }

    /** What an admin does before giving it the next world: another pack or version in the form. */
    private function editForNextWorld(Server $server): void
    {
        $server->refresh()->forceFill(['minecraft_version' => '26.4', 'pack_url' => 'https://example.com/other-pack.zip'])->save();
    }

    private function assertPlayedOn263(WorldArchive $world): void
    {
        $settings = $world->refresh()->settings;
        $this->assertSame(['26.3', null, 'Vanilla 26.3'], [$settings['minecraft_version'] ?? null, $settings['pack_url'] ?? null, $settings['label'] ?? null]);
    }

    public function test_a_replaced_world_keeps_what_its_own_stop_noted(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $this->editForNextWorld($server);

        $this->upload();

        $this->assertTrue($played->refresh()->wasReplaced());
        $this->assertPlayedOn263($played);
    }

    public function test_an_old_copy_of_the_server_never_ends_up_in_a_note(): void
    {
        $server = $this->server();
        $old = Server::query()->findOrFail($server->id);
        // No note of its own, as a world from before this: the server as it is now counts.
        $played = $this->saved($server);
        $played->forceFill(['settings' => null])->save();
        $server->forceFill(['minecraft_version' => '26.4'])->save();

        app(Archives::class)->record($old, 'survival/slow.zip', 1, null, 'import');
        $this->assertSame('26.4', $played->refresh()->settings['minecraft_version'] ?? null);

        // A stop with an old copy, too.
        $save = app(Archives::class)->record($old, 'survival/save.zip', 1, 'x', 'save');
        $this->assertSame('26.4', $save->settings['minecraft_version'] ?? null);
    }

    public function test_the_version_an_update_moves_to_is_noted_with_its_save(): void
    {
        $server = $this->server();
        $server->minecraft_version = '26.4';

        $this->assertSame('26.4', $this->saved($server)->settings['minecraft_version'] ?? null);
    }

    public function test_a_switch_leaves_a_world_with_its_own_note(): void
    {
        $server = $this->server();
        $older = $this->saved($server);
        $played = $this->saved($server, 'newer');
        $this->editForNextWorld($server);

        $this->useWorld($older)->assertSessionHasNoErrors();

        $this->assertTrue($played->refresh()->wasReplaced());
        $this->assertPlayedOn263($played);
        $this->assertNull($server->refresh()->pack_url);
    }

    public function test_the_note_stays_with_a_world_that_is_current_again(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $this->upload();
        $this->useWorld($played)->assertSessionHasNoErrors();
        $this->assertSame(['save', null], [$played->refresh()->settings['reason'] ?? null, $played->pinned_at]);

        $this->editForNextWorld($server);
        $this->upload();

        $this->assertPlayedOn263($played);
    }

    public function test_starting_over_keeps_what_the_worlds_own_stop_noted(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $updates = app(VersionUpdates::class);

        // Twice: a rollback leaves the note on the world, so the second time is right as well.
        for ($i = 0; $i < 2; $i++) {
            $this->editForNextWorld($server);
            $updates->startOver($server->refresh(), ['software' => 'paper', 'minecraft_version' => '26.4']);
            $this->assertTrue($played->refresh()->isBeforeStartOver());
            $this->assertPlayedOn263($played);

            $updates->rollback($server->refresh());
            $this->assertSame([Software::Vanilla, '26.3', null], [$server->refresh()->software, $server->minecraft_version, $server->pack_url]);
        }
    }

    private function deleteWorld(WorldArchive $archive, string $slug = 'survival'): TestResponse
    {
        return $this->actingAs($this->admin)->delete("/admin/servers/{$slug}/world/{$archive->id}");
    }

    private function assertNotDeleted(WorldArchive $archive, TestResponse $response, string $why): void
    {
        $response->assertSessionHasErrors('delete_world');
        $this->assertStringContainsString($why, (string) session('errors')->first('delete_world'));
        $this->assertNotNull($archive->fresh());
    }

    public function test_an_admin_deletes_a_kept_world_and_nothing_else(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $wrong = $this->upload();

        $this->deleteWorld($played)->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', "Deleted {$played->fileName()} for good.");

        $this->assertNull($played->fresh());
        $this->assertFalse($this->onStorage($played));
        $this->assertSame($wrong->id, $server->refresh()->current_world_archive_id);
        $this->assertTrue($this->onStorage($wrong));

        // From a page that still lists it.
        $this->deleteWorld($played)->assertSessionHasErrors(['delete_world' => "Not deleted: That world isn't in the list any more."]);
    }

    public function test_the_current_world_is_never_deleted_not_even_from_an_old_page(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $wrong = $this->upload();
        $this->assertNotDeleted($wrong, $this->deleteWorld($wrong), 'is the current world now');

        // Switched back in another tab.
        $this->useWorld($played)->assertSessionHasNoErrors();
        $this->assertNotDeleted($played, $this->deleteWorld($played), 'is the current world now');

        $this->assertTrue($this->onStorage($played) && $this->onStorage($wrong));
    }

    public function test_nothing_is_deleted_while_a_run_is_active_or_a_start_has_the_lock(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $this->upload();
        $run = new ServerRun;
        $run->server_id = $server->id;
        $run->active_server_id = $server->id;

        foreach ([RunStatus::Provisioning, RunStatus::Online, RunStatus::Stopping, RunStatus::StopFailed] as $status) {
            $run->status = $status;
            $run->save();
            $this->assertNotDeleted($played, $this->deleteWorld($played), 'Stop Survival first.');
        }

        $run->active_server_id = null;
        $run->save();
        $lock = Cache::lock('mvm:start', 60);
        $this->assertTrue($lock->get());
        Sleep::fake(syncWithCarbon: true);
        $this->assertNotDeleted($played, $this->deleteWorld($played), 'Another server is being started right now');
        $lock->release();

        $this->assertTrue($this->onStorage($played));
        $this->deleteWorld($played)->assertSessionHasNoErrors();
    }

    public function test_a_file_another_row_points_to_stays(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $this->upload();
        $world = new DeletedWorld;
        $world->forceFill(['server_name' => 'Old', 'server_slug' => 'old', 'server' => [], 'path' => $played->path, 'size' => $played->size, 'archive' => []])->save();

        $this->assertNotDeleted($played, $this->deleteWorld($played), 'of another or a deleted server');
        $world->delete();
        $other = Server::factory()->create(['slug' => 'other']);
        $twin = $played->replicate();
        $twin->server_id = $other->id;
        $twin->save();
        $this->assertNotDeleted($played, $this->deleteWorld($played), 'of another or a deleted server');

        $this->assertTrue($this->onStorage($played));
    }

    public function test_the_row_stays_until_storage_has_really_deleted_the_file(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $this->upload();
        $folder = dirname($this->storageRoot.'/'.$played->path);

        // Storage refuses.
        chmod($folder, 0555);

        try {
            $this->assertNotDeleted($played, $this->deleteWorld($played), "World storage didn't delete");
        } finally {
            chmod($folder, 0755);
        }

        $this->assertTrue($this->onStorage($played));
        $this->assertFalse(Archives::isBeingDeleted($played->id));

        // Not set up any more.
        WorldStorageSetting::query()->delete();
        $this->assertNotDeleted($played, $this->deleteWorld($played), "World storage isn't set up yet");

        // Another storage server, where the file never was.
        $this->saveSettings();
        rename($this->storageRoot.'/'.$played->path, $this->storageRoot.'/elsewhere.zip');
        $this->assertNotDeleted($played, $this->deleteWorld($played), 'Was the storage server changed?');
    }

    public function test_a_switch_to_a_world_that_was_just_deleted_is_refused(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $wrong = $this->upload();
        $this->deleteWorld($played)->assertSessionHasNoErrors();

        // Its page's check passed just before the delete; the switch got the lock after it.
        try {
            app(VersionUpdates::class)->useWorld($server->refresh(), $played);
            $this->fail('Expected a refusal.');
        } catch (UpdateRefused $e) {
            $this->assertSame('That world has just been deleted.', $e->getMessage());
        }

        $this->assertSame($wrong->id, $server->refresh()->current_world_archive_id);
    }

    public function test_a_world_that_is_being_deleted_cant_be_used_or_deleted_again(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $wrong = $this->upload();
        // Storage is still busy with it: the start lock is free again by then.
        $claim = Cache::lock("mvm:world-delete:{$played->id}", 60);
        $this->assertTrue($claim->get());

        $this->useWorld($played)->assertSessionHasErrors(['use' => 'That world has just been deleted.']);
        $this->assertNotDeleted($played, $this->deleteWorld($played), 'is being deleted already');
        $this->assertSame($wrong->id, $server->refresh()->current_world_archive_id);

        // Storage refused after all: it can be used again.
        $claim->release();
        $this->useWorld($played)->assertSessionHasNoErrors();
        $this->assertSame($played->id, $server->refresh()->current_world_archive_id);
    }

    public function test_deleting_the_world_from_before_a_start_over_takes_the_way_back(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        app(VersionUpdates::class)->startOver($server, ['software' => 'paper', 'minecraft_version' => '26.4']);
        $this->actingAs($this->admin)->get('/admin/servers/survival/edit')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('rollback.version', 'Vanilla 26.3')
            ->where('world.archives.0.pinned_for', 'Paper 26.4')->where('world.archives.0.start_over', true));

        $this->deleteWorld($played)->assertSessionHasNoErrors();

        $this->get('/admin/servers/survival/edit')->assertInertia(fn (AssertableInertia $page) => $page->where('rollback', null)->has('world.archives', 0));
    }

    public function test_an_import_keeps_the_world_it_replaces(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        app(WorldStorage::class)->disk()->put('survival/import/big.zip', (string) file_get_contents($this->makeZip(['world/level.dat' => 'x'])));

        $this->actingAs($this->admin)->post('/admin/servers/survival/world/import', ['name' => 'big.zip'])->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Imported big.zip. Survival starts with it next time, and that start checks it. The world from before is kept.');

        $this->assertTrue($played->refresh()->wasReplaced());
        $this->assertTrue($server->refresh()->currentWorldArchive?->has_level);
    }

    public function test_an_ordinary_save_isnt_kept_for_ever(): void
    {
        $server = $this->server();
        $first = $this->saved($server);

        for ($i = 0; $i < 3; $i++) {
            $this->saved($server, "later {$i}");
        }

        $this->assertNull($first->fresh());
        $this->assertSame(0, WorldArchive::query()->whereNotNull('pinned_at')->count());
    }

    public function test_an_older_save_brings_its_own_software_back(): void
    {
        $server = $this->server();
        $older = $this->saved($server);
        $server->forceFill(['minecraft_version' => '26.4'])->save();
        $this->saved($server, 'newer');

        $this->useWorld($older)->assertSessionHasNoErrors();

        $this->assertSame('26.3', $server->refresh()->minecraft_version);
    }

    public function test_a_save_from_before_this_never_opens_in_an_older_version(): void
    {
        $server = $this->server();
        $older = $this->saved($server);
        $older->forceFill(['settings' => null, 'world_version' => '26.4'])->save();
        $current = $this->saved($server, 'newer');

        $this->useWorld($older)->assertSessionHasErrors('use');

        $this->assertSame($current->id, $server->refresh()->current_world_archive_id);
    }

    public function test_switching_is_refused_while_running_or_when_the_file_is_gone(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $wrong = $this->upload();
        $run = new ServerRun;
        $run->server_id = $server->id;
        $run->active_server_id = $server->id;
        $run->status = RunStatus::Online;
        $run->save();

        $this->useWorld($played)->assertSessionHasErrors(['use' => 'Stop Survival first: its stop would save over the world you go back to.']);
        $run->active_server_id = null;
        $run->save();

        app(WorldStorage::class)->disk()->put($played->path, 'cut');
        $this->useWorld($played)->assertSessionHasErrors('use');
        app(WorldStorage::class)->disk()->delete($played->path);
        $this->useWorld($played)->assertSessionHasErrors('use');
        $this->useWorld($wrong)->assertSessionHasErrors('use');

        $this->assertSame($wrong->id, $server->refresh()->current_world_archive_id);
        $this->assertTrue($played->refresh()->wasReplaced());
    }

    public function test_only_admins_and_only_the_servers_own_worlds(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $other = Server::factory()->create(['slug' => 'other']);

        $this->post("/admin/servers/survival/world/{$played->id}/use")->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->post("/admin/servers/survival/world/{$played->id}/use")->assertNotFound();
        $this->actingAs($this->admin)->post("/admin/servers/other/world/{$played->id}/use")->assertNotFound();
        $this->assertNull($other->refresh()->current_world_archive_id);

        $this->upload();
        $this->assertNotDeleted($played, $this->deleteWorld($played, 'other'), "isn't in the list");
        $this->actingAs(User::factory()->create())->delete("/admin/servers/survival/world/{$played->id}")->assertNotFound();
        $this->app['auth']->logout();
        $this->delete("/admin/servers/survival/world/{$played->id}")->assertRedirect('/login');
        $this->assertTrue($this->onStorage($played));
    }

    public function test_a_zip_without_a_world_gets_a_warning(): void
    {
        $server = $this->server();

        $this->assertFalse($this->upload(['mods/a.jar' => 'x', 'not-level.dat' => 'x'])->has_level);
        $this->upload();
        $this->post('/admin/servers/survival/world', ['archive' => new UploadedFile($this->makeZip(['cat.jpg' => 'x']), 'a.zip', 'application/zip', null, true)])
            ->assertInertiaFlash('toast.type', 'warning');
        $this->assertTrue($this->upload(['Pack/world/level.dat' => 'x'])->has_level);
        $this->get('/admin/servers/survival/edit')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('world.archives.0.has_level', true)->where('world.archives.1.has_level', false));
        $this->assertNotNull($server->refresh()->current_world_archive_id);
    }

    public function test_a_deleted_server_keeps_a_replaced_world_with_its_own_software(): void
    {
        $server = $this->server();
        $played = $this->saved($server);
        $this->upload();
        $server->refresh()->forceFill(['minecraft_version' => '26.4'])->save();

        $this->actingAs($this->admin)->delete('/admin/servers/survival', ['delete_archives' => '1'])->assertSessionHasNoErrors();

        $this->assertSame(2, DeletedWorld::query()->count());
        $kept = DeletedWorld::query()->where('path', $played->path)->sole();
        $this->assertSame('Vanilla 26.3', $kept->label);
        $this->post("/admin/world-storage/deleted/{$kept->id}/restore")->assertSessionHasNoErrors();
        $this->assertSame('26.3', Server::query()->sole()->minecraft_version);
    }
}
