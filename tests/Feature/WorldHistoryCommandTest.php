<?php

namespace Tests\Feature;

use App\Cloud\CloudProvider;
use App\Cloud\FakeCloudProvider;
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
        $this->assertStringContainsString('vanilla/from-a-deleted-server.zip, 0 MB', $output);
        $this->assertSame(1, substr_count($output, $archive->path), 'A known save is not listed as unknown.');
        // Safe to paste somewhere.
        $this->assertNotSame('', $ip);
        $this->assertStringNotContainsString($ip, $output);
        $this->assertStringNotContainsString('storage.example.com', $output);
        // Nothing changed.
        $this->assertTrue($disk->exists('vanilla/from-a-deleted-server.zip'));
        $this->assertTrue($disk->exists($archive->path));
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
