<?php

namespace Tests\Feature\WorldStorage;

use App\Cloud\CloudProvider;
use App\Cloud\FakeCloudProvider;
use App\Enums\RunStatus;
use App\Http\Controllers\Admin\WorldArchiveController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\Servers\FakeRemoteShell;
use App\Servers\RemoteShell;
use App\Servers\ServerLauncher;
use App\Servers\WorldSync;
use App\WorldStorage\Archives;
use App\WorldStorage\WorldStorage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\Fluent\AssertableJson;
use Inertia\Testing\AssertableInertia;

/**
 * Imports (#6092): a zip too big for a browser upload is copied into `<slug>/import/` on the
 * storage server by hand, and the admin page makes it the current world where it is. Its
 * first start checks it on the VPS and reports the SHA-256 back.
 */
class WorldImportTest extends WorldStorageTestCase
{
    private function putImport(string $slug, string $name, string $bytes): string
    {
        File::ensureDirectoryExists($this->storageRoot."/{$slug}/import");
        file_put_contents($this->storageRoot."/{$slug}/import/{$name}", $bytes);

        return "{$slug}/import/{$name}";
    }

    public function test_the_import_folder_is_listed_only_when_asked_for(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();
        $this->putImport('atm9', 'big-world.zip', 'zip bytes');
        $this->putImport('atm9', 'has space.zip', 'zip bytes');
        $this->putImport('atm9', 'empty.zip', '');
        $this->putImport('atm9', 'notes.txt', 'not a zip');
        // A zip that's already an archive isn't offered again.
        $used = $this->putImport('atm9', 'used.zip', 'used');
        app(Archives::class)->record($server, $used, 4, null, 'import');

        // A plain visit doesn't touch the storage server's folder.
        $this->actingAs($admin)->get('/admin/servers/atm9/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('imports'));

        $this->actingAs($admin)->get('/admin/servers/atm9/edit', [
            'X-Inertia' => 'true',
            'X-Inertia-Partial-Component' => 'admin/servers/Edit',
            'X-Inertia-Partial-Data' => 'imports',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        ])->assertOk()->assertJson(fn (AssertableJson $json) => $json
            ->where('props.imports.folder', 'minecraft-worlds/atm9/import/ on storage.example.com')
            ->where('props.imports.error', null)
            ->has('props.imports.files', 3)
            ->etc());

        $files = collect(app(Archives::class)->waitingImports($server))->keyBy('name');
        $this->assertSame(['big-world.zip', 'empty.zip', 'has space.zip'], $files->keys()->sort()->values()->all());
        $this->assertTrue($files['big-world.zip']['usable']);
        $this->assertSame(9, $files['big-world.zip']['size']);
        $this->assertFalse($files['has space.zip']['usable']);
        $this->assertFalse($files['empty.zip']['usable']);
    }

    public function test_an_s3_folder_is_shown_as_its_object_key(): void
    {
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings(['driver' => 's3', 'host' => 's3.example.com', 'port' => 443, 'bucket' => 'worlds', 'root' => 'mvm', 'host_key' => null, 'endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1']);

        $imports = WorldArchiveController::importsFor($server, app(Archives::class), app(WorldStorage::class));

        $this->assertSame('s3://worlds/mvm/atm9/import/', $imports['folder']);
        $this->assertSame([], $imports['files']);
        $this->assertNull($imports['error']);
    }

    public function test_using_an_import_makes_it_the_current_world_unchecked(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();
        $path = $this->putImport('atm9', 'big-world.zip', 'seventeen gigabytes, honestly');

        $this->actingAs($admin)->from('/admin/servers/atm9/edit')
            ->post('/admin/servers/atm9/world/import', ['name' => 'big-world.zip'])
            ->assertRedirect('/admin/servers/atm9/edit')
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Imported big-world.zip. '.$server->name.' starts with it next time, and that start checks it.');

        $archive = WorldArchive::query()->sole();
        $this->assertSame($path, $archive->path);
        $this->assertSame('import', $archive->source);
        $this->assertSame(29, $archive->size);
        $this->assertNull($archive->sha256);
        $this->assertNull($archive->files);
        $this->assertFalse($archive->isChecked());
        $this->assertSame($admin->id, $archive->uploaded_by);
        $this->assertSame($archive->id, $server->fresh()?->current_world_archive_id);
        // Nothing was copied or moved.
        $this->assertFileExists($this->storageRoot.'/'.$path);

        $this->actingAs($admin)->get('/admin/servers/atm9/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('world.archives.0.checked', false)
                ->where('world.archives.0.source', 'import'));

        // The same file can't be used twice.
        $this->actingAs($admin)->post('/admin/servers/atm9/world/import', ['name' => 'big-world.zip'])
            ->assertSessionHasErrors(['import' => "big-world.zip is already one of {$server->name}'s archives."]);
    }

    public function test_unusable_names_missing_files_and_running_servers_are_refused(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);
        $other = Server::factory()->create(['slug' => 'other']);
        $this->saveSettings();
        $this->putImport('atm9', 'has space.zip', 'x');
        $this->putImport('atm9', 'empty.zip', '');
        $this->putImport('other', 'theirs.zip', 'x');

        $rename = 'Rename the file to letters, digits, dots, dashes and underscores (ending .zip, .tar.gz or .tgz) first.';

        foreach (['has space.zip', '../other/import/theirs.zip', 'a..zip', '.hidden.zip', 'world.rar', 'sub/x.zip'] as $name) {
            $this->actingAs($admin)->post('/admin/servers/atm9/world/import', ['name' => $name])
                ->assertSessionHasErrors(['import' => $rename]);
        }

        // Another server's import folder isn't reachable by name.
        $this->actingAs($admin)->post('/admin/servers/atm9/world/import', ['name' => 'theirs.zip'])
            ->assertSessionHasErrors(['import' => "There's no theirs.zip in atm9/import/ any more."]);
        $this->actingAs($admin)->post('/admin/servers/atm9/world/import', ['name' => 'empty.zip'])
            ->assertSessionHasErrors(['import' => 'empty.zip is empty.']);

        $this->putImport('atm9', 'good.zip', 'x');
        $run = new ServerRun;
        $run->server_id = $server->id;
        $run->active_server_id = $server->id;
        $run->status = RunStatus::Online;
        $run->save();

        $this->actingAs($admin)->post('/admin/servers/atm9/world/import', ['name' => 'good.zip'])
            ->assertSessionHasErrors(['import' => "Stop {$server->name} first: its stop would save over the import."]);

        $this->assertSame(0, WorldArchive::query()->count());
        $this->assertNull($other->fresh()?->current_world_archive_id);
    }

    public function test_players_cant_import(): void
    {
        $player = User::factory()->create();
        Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();
        $this->putImport('atm9', 'good.zip', 'x');

        $this->post('/admin/servers/atm9/world/import', ['name' => 'good.zip'])->assertRedirect('/login');
        $this->actingAs($player)->post('/admin/servers/atm9/world/import', ['name' => 'good.zip'])->assertNotFound();
        $this->assertSame(0, WorldArchive::query()->count());
    }

    public function test_import_needs_world_storage(): void
    {
        $admin = User::factory()->admin()->create();
        Server::factory()->create(['slug' => 'atm9']);

        $this->actingAs($admin)->post('/admin/servers/atm9/world/import', ['name' => 'good.zip'])
            ->assertSessionHasErrors(['import' => 'World storage isn\'t set up yet: fill it in under Admin → World storage.']);
    }

    public function test_the_first_start_checks_the_import_and_records_its_hash_and_files(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();
        $zip = $this->makeZip(['big/server.properties' => "motd=Imported\n", 'big/world/level.dat' => 'level']);
        $bytes = (string) file_get_contents($zip);
        $path = $this->putImport('atm9', 'big-world.zip', $bytes);
        $archive = app(Archives::class)->adoptImport($server, 'big-world.zip', $admin);

        $launcher = $this->app->make(ServerLauncher::class);
        $run = $launcher->start($server, $admin, null)->refresh();
        $cloud = $this->app->make(CloudProvider::class);
        $this->assertInstanceOf(FakeCloudProvider::class, $cloud);
        $cloud->setStatus((int) $run->provider_server_id, 'running');
        $this->artisan('servers:watch')->assertSuccessful();

        $run->refresh();
        $this->assertSame(RunStatus::Online, $run->status);
        $this->assertSame($archive->id, $run->world_archive_id);

        // The script was written to work the hash out, not compare it.
        $shell = $this->app->make(RemoteShell::class);
        $this->assertInstanceOf(FakeRemoteShell::class, $shell);
        $script = collect($shell->files())->firstWhere('path', WorldSync::DIR.'/prepare.sh')['contents'] ?? '';
        $this->assertStringContainsString("P='{$path}'", $script);
        $this->assertStringContainsString('echo "world_sha256=$sum"', $script);
        $this->assertStringNotContainsString('SHA-256 differs', $script);
        $this->assertStringContainsString("if [ \"\$size\" != '".strlen($bytes)."' ]", $script);

        $archive->refresh();
        $this->assertTrue($archive->isChecked());
        $this->assertSame(hash('sha256', $bytes), $archive->sha256);
        $this->assertSame(['server.properties' => "motd=Imported\n"], $archive->files);

        // The run's log doesn't carry the base64 file lines.
        $this->assertStringNotContainsString('mvmfile', (string) $run->logs()->pluck('line')->implode("\n"));
    }

    public function test_a_failed_first_start_leaves_the_import_unchecked(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();
        $this->putImport('atm9', 'bad.zip', 'whatever');
        $archive = app(Archives::class)->adoptImport($server, 'bad.zip', $admin);
        $shell = $this->app->make(RemoteShell::class);
        $this->assertInstanceOf(FakeRemoteShell::class, $shell);
        $shell->failMatching(WorldSync::PREPARE_COMMAND, 27, 'world_sha256='.str_repeat('a', 64)."\nThe saved world has a symbolic link.\n");

        $run = $this->app->make(ServerLauncher::class)->start($server, $admin, null)->refresh();
        $cloud = $this->app->make(CloudProvider::class);
        $this->assertInstanceOf(FakeCloudProvider::class, $cloud);
        $cloud->setStatus((int) $run->provider_server_id, 'running');
        $this->artisan('servers:watch')->assertSuccessful();

        $this->assertSame(RunStatus::Failed, $run->refresh()->status);
        $this->assertNull($archive->refresh()->sha256);
    }

    public function test_a_checked_archive_is_never_overwritten(): void
    {
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();
        $archive = app(Archives::class)->record($server, 'atm9/x.zip', 1, str_repeat('b', 64), 'upload');

        app(Archives::class)->markChecked($archive, str_repeat('c', 64), []);
        $this->assertSame(str_repeat('b', 64), $archive->refresh()->sha256);

        $import = app(Archives::class)->record($server, 'atm9/import/y.zip', 1, null, 'import', files: null);
        app(Archives::class)->markChecked($import, 'not-a-hash', []);
        $this->assertNull($import->refresh()->sha256);
    }

    public function test_old_imports_are_pruned_like_any_archive(): void
    {
        $server = Server::factory()->create(['slug' => 'atm9']);
        $admin = User::factory()->admin()->create();
        $this->saveSettings();
        $archives = app(Archives::class);
        $first = $this->putImport('atm9', 'first.zip', 'one');
        $archives->adoptImport($server, 'first.zip', $admin);

        File::ensureDirectoryExists($this->storageRoot.'/atm9');
        for ($i = 1; $i <= 3; $i++) {
            file_put_contents($this->storageRoot."/atm9/{$i}-save.zip", "save {$i}");
            $archives->record($server->fresh() ?? $server, "atm9/{$i}-save.zip", 6, hash('sha256', "save {$i}"), 'save');
        }

        $this->assertFileDoesNotExist($this->storageRoot.'/'.$first);
        $this->assertSame(3, WorldArchive::query()->count());
    }
}
