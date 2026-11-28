<?php

namespace Tests\Feature\WorldStorage;

use App\Enums\RunStatus;
use App\Jobs\ImportWorldFromLink;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\WorldStorage\LinkImports;
use App\WorldStorage\Links\FakeLinkFetcher;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

/**
 * Imports from a download link (#6094). In testing the fetcher is FakeLinkFetcher, which
 * serves `.fake-links/<name>` from the fake storage folder at https://fake-links.invalid/<name>;
 * the queue is sync, so the job runs inside the request.
 */
class LinkImportTest extends WorldStorageTestCase
{
    private function link(string $name, string $bytes): string
    {
        File::ensureDirectoryExists($this->storageRoot.'/'.FakeLinkFetcher::FOLDER);
        file_put_contents($this->storageRoot.'/'.FakeLinkFetcher::FOLDER.'/'.$name, $bytes);

        return 'https://'.FakeLinkFetcher::HOST.'/'.$name.'?X-Amz-Signature=secret-signature';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function importStatus(Server $server): ?array
    {
        return app(LinkImports::class)->status($server->fresh() ?? $server);
    }

    public function test_a_link_is_streamed_into_storage_and_becomes_the_current_world(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();
        $zip = (string) file_get_contents($this->makeZip(['server.properties' => "motd=Linked\n", 'world/level.dat' => 'level']));

        foreach (['world.zip', 'nolength-world.zip'] as $name) {
            $response = $this->actingAs($admin)->from('/admin/servers/atm9/edit')
                ->post('/admin/servers/atm9/world/link', ['url' => $this->link($name, $zip)])
                ->assertRedirect('/admin/servers/atm9/edit')
                ->assertSessionHasNoErrors();

            $archive = WorldArchive::query()->latest('id')->firstOrFail();
            $response->assertInertiaFlash('toast.message', "Imported {$archive->fileName()}. {$server->name} starts with it next time, and that start checks it.");
            $this->assertSame('import', $archive->source);
            $this->assertMatchesRegularExpression('#^atm9/\d{8}-\d{6}-[a-z0-9]{6}-link\.zip$#', $archive->path);
            $this->assertSame(strlen($zip), $archive->size);
            $this->assertNull($archive->sha256, 'Checked by its first start.');
            $this->assertSame($admin->id, $archive->uploaded_by);
            $this->assertSame($zip, file_get_contents($this->storageRoot.'/'.$archive->path));
            $this->assertSame($archive->id, $server->fresh()?->current_world_archive_id);

            $status = $this->importStatus($server);
            $this->assertSame('done', $status['state'] ?? null);
            $this->assertSame(FakeLinkFetcher::HOST, $status['host']);
            $this->assertSame($archive->fileName(), $status['file_name']);
        }

        // The page shows the outcome, and the link (with its signature) is nowhere on it.
        $this->actingAs($admin)->get('/admin/servers/atm9/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('linkImport.state', 'done')
                ->where('linkMaxGb', 50))
            ->assertDontSee('secret-signature');
    }

    public function test_bad_downloads_fail_and_leave_nothing_behind(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();

        $cases = [
            'https://'.FakeLinkFetcher::HOST.'/missing.zip' => 'The link answered HTTP 404.',
            $this->link('page.zip', '<!doctype html><title>Sign in to download</title>') => "That link didn't give a zip or tar.gz file (it may be a web page: use the direct download link).",
            $this->link('tiny.zip', 'PK') => "That link didn't give a zip or tar.gz file (it may be a web page: use the direct download link).",
            'https://elsewhere.example/world.zip' => "Couldn't find elsewhere.example.",
        ];

        foreach ($cases as $url => $error) {
            $this->actingAs($admin)->post('/admin/servers/atm9/world/link', ['url' => $url])->assertSessionHasNoErrors();

            $status = $this->importStatus($server);
            $this->assertSame('failed', $status['state'] ?? null, $url);
            $this->assertSame($error, $status['error']);
        }

        $this->assertSame(0, WorldArchive::query()->count());
        $this->assertSame([], is_dir($this->storageRoot.'/atm9') ? File::allFiles($this->storageRoot.'/atm9') : [], 'No partial file is left.');
    }

    public function test_refusals_before_anything_is_queued(): void
    {
        Queue::fake([ImportWorldFromLink::class]);
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);

        $this->actingAs($admin)->post('/admin/servers/atm9/world/link', ['url' => 'https://example.com/w.zip'])
            ->assertSessionHasErrors(['url' => 'World storage isn\'t set up yet: fill it in under Admin → World storage.']);

        $this->saveSettings();

        foreach (['http://example.com/w.zip', 'ftp://example.com/w.zip', 'example.com/w.zip', 'https://'] as $url) {
            $this->actingAs($admin)->post('/admin/servers/atm9/world/link', ['url' => $url])
                ->assertSessionHasErrors(['url' => 'Give a full https:// link.']);
        }

        $run = new ServerRun;
        $run->server_id = $server->id;
        $run->active_server_id = $server->id;
        $run->status = RunStatus::Online;
        $run->save();
        $this->actingAs($admin)->post('/admin/servers/atm9/world/link', ['url' => 'https://example.com/w.zip'])
            ->assertSessionHasErrors(['url' => "Stop {$server->name} first: its stop would save over the import."]);

        Queue::assertNothingPushed();
    }

    public function test_the_job_is_encrypted_and_one_import_runs_at_a_time(): void
    {
        Queue::fake([ImportWorldFromLink::class]);
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();
        $url = 'https://downloads.example.com/w.zip?X-Amz-Signature=secret-signature';

        $this->actingAs($admin)->post('/admin/servers/atm9/world/link', ['url' => $url])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.message', 'Downloading from downloads.example.com into world storage. This page shows how far it got.');

        Queue::assertPushed(ImportWorldFromLink::class, fn (ImportWorldFromLink $job) => $job->url === $url && $job->serverId === $server->id && $job->tries === 1 && $job->timeout === 14400);
        $this->assertInstanceOf(ShouldBeEncrypted::class, new ImportWorldFromLink(1, 1, $url));
        $this->assertSame('queued', $this->importStatus($server)['state'] ?? null);
        $this->assertGreaterThan(14400, (int) config('queue.connections.database.retry_after'), 'The queue must not hand a running import to a second worker.');

        $this->actingAs($admin)->post('/admin/servers/atm9/world/link', ['url' => $url])
            ->assertSessionHasErrors(['url' => 'An import from a link is already going for this server.']);
        Queue::assertPushed(ImportWorldFromLink::class, 1);

        // A worker that died mid-download stops counting as "going" after ten minutes.
        app(LinkImports::class)->fail($server, 'downloads.example.com', 'x');
        $this->actingAs($admin)->post('/admin/servers/atm9/world/link', ['url' => $url])->assertSessionHasNoErrors();
        Queue::assertPushed(ImportWorldFromLink::class, 2);
    }

    public function test_a_server_started_during_the_download_keeps_its_world(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();
        $url = $this->link('world.zip', (string) file_get_contents($this->makeZip(['a' => 'b'])));
        $run = new ServerRun;
        $run->server_id = $server->id;
        $run->active_server_id = $server->id;
        $run->status = RunStatus::Starting;
        $run->save();

        // As if it was queued before the start.
        app(LinkImports::class)->run($server, $admin, $url);

        $this->assertSame('failed', $this->importStatus($server)['state'] ?? null);
        $this->assertSame(0, WorldArchive::query()->count());
    }

    public function test_players_cant_import_from_a_link(): void
    {
        $player = User::factory()->create();
        Server::factory()->create(['slug' => 'atm9']);
        $this->saveSettings();

        $this->post('/admin/servers/atm9/world/link', ['url' => 'https://example.com/w.zip'])->assertRedirect('/login');
        $this->actingAs($player)->post('/admin/servers/atm9/world/link', ['url' => 'https://example.com/w.zip'])->assertNotFound();
    }
}
