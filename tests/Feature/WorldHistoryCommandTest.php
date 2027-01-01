<?php

namespace Tests\Feature;

use App\Cloud\CloudProvider;
use App\Cloud\FakeCloudProvider;
use App\Enums\Visibility;
use App\Models\DeletedWorld;
use App\Models\Server;
use App\Models\WorldStorageSetting;
use App\Servers\ServerLauncher;
use App\WorldStorage\WorldStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

class WorldHistoryCommandTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeWorldStorage();
        Notification::fake();
    }

    private function history(string $arguments = ''): string
    {
        $this->assertSame(0, Artisan::call(trim("app:world-history {$arguments}")));

        return Artisan::output();
    }

    public function test_it_lists_runs_saves_and_zips_no_server_knows(): void
    {
        $server = Server::factory()->create(['name' => 'Vanilla', 'slug' => 'vanilla']);
        $launcher = $this->app->make(ServerLauncher::class);
        $run = $launcher->start($server, null, null)->refresh();
        $cloud = $this->app->make(CloudProvider::class);
        $this->assertInstanceOf(FakeCloudProvider::class, $cloud);
        $cloud->setStatus((int) $run->provider_server_id, 'running');
        $this->artisan('servers:watch')->assertSuccessful();
        $ip = (string) $run->refresh()->ipv4;
        $launcher->requestStop($run, 'admin');

        $archive = $server->worldArchives()->sole();
        $disk = $this->app->make(WorldStorage::class)->disk();
        $disk->put('vanilla/from-a-deleted-server.zip', 'zip');

        $output = $this->history();

        $this->assertStringContainsString("run {$run->id}: ", $output);
        $this->assertStringContainsString("started with no save, made save {$archive->id}", $output);
        $this->assertStringContainsString("{$archive->path}, current", $output);
        $this->assertStringContainsString('vanilla/(a file someone named), 0 MB', $output);
        $this->assertStringNotContainsString('from-a-deleted-server', $output);
        $this->assertStringContainsString('vanilla/from-a-deleted-server.zip, 0 MB', $this->history('--names'));
        $this->assertSame(1, substr_count($output, $archive->path), 'A known save is not listed as unknown.');
        // Safe to paste somewhere.
        $this->assertNotSame('', $ip);
        $this->assertStringNotContainsString($ip, $output);
        $this->assertStringNotContainsString('storage.example.com', $output);
        // Nothing changed.
        $this->assertTrue($disk->exists('vanilla/from-a-deleted-server.zip'));
        $this->assertTrue($disk->exists($archive->path));
    }

    public function test_one_slug_shows_nothing_of_the_others_and_hidden_servers_are_marked(): void
    {
        Server::factory()->create(['slug' => 'open', 'visibility' => Visibility::Public]);
        Server::factory()->create(['slug' => 'secret', 'visibility' => Visibility::Link]);

        foreach (['open', 'secret', 'open-2'] as $slug) {
            DeletedWorld::query()->forceCreate([
                'server_name' => $slug, 'server_slug' => $slug, 'path' => "{$slug}/20261201-101500-abc123-save.zip",
                'server' => [], 'archive' => [], 'size' => 5_242_880, 'saved_at' => now(), 'delete_after' => now()->addDays(30),
            ]);
            $this->app->make(WorldStorage::class)->disk()->put("{$slug}/20261202-101500-def456-upload.zip", 'zip');
        }

        $output = $this->history('open');

        $this->assertStringContainsString('## open (server', $output);
        $this->assertStringContainsString('open/20261201-101500-abc123-save.zip', $output);
        $this->assertStringContainsString('open/20261202-101500-def456-upload.zip, 0 MB', $output);
        $this->assertStringNotContainsString('secret', $output);
        $this->assertStringNotContainsString('open-2', $output);

        $all = $this->history();
        $this->assertMatchesRegularExpression('/^## secret \(server \d+\) \[Link only\], made/m', $all);
        $this->assertMatchesRegularExpression('/^## open \(server \d+\), made/m', $all);
        $this->assertStringContainsString('open-2/20261202-101500-def456-upload.zip', $all);
    }

    public function test_it_can_show_one_server_and_survives_missing_storage(): void
    {
        Server::factory()->create(['slug' => 'one']);
        Server::factory()->create(['slug' => 'two']);
        WorldStorageSetting::query()->delete();

        $output = $this->history('two');

        $this->assertStringContainsString('## two', $output);
        $this->assertStringNotContainsString('## one', $output);
        $this->assertStringContainsString("World storage couldn't be read.", $output);
        $this->assertStringContainsString('No server has the slug three.', $this->history('three'));
    }
}
