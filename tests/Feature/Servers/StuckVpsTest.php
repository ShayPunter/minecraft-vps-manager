<?php

namespace Tests\Feature\Servers;

use App\Cloud\CloudProvider;
use App\Cloud\CloudServer;
use App\Cloud\FakeCloudProvider;
use App\Cloud\ServerSpec;
use App\Enums\RunStatus;
use App\Jobs\ProvisionServerRun;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Notifications\ServerAlert;
use App\Servers\FakeRemoteShell;
use App\Servers\ServerLauncher;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

/**
 * Shay, Nov 29: "if a vps cant be provisioned it should fail and not remain stuck in
 * starting vps". A start whose VPS isn't made and running within minecraft.vps_timeout_minutes
 * (10) fails then, whatever its boot timeout, and a broken provision job fails it at once.
 */
class StuckVpsTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeWorldStorage();
        Notification::fake();
        User::factory()->admin()->create(); // alerts go to admins
    }

    private function cloud(): FakeCloudProvider
    {
        $cloud = $this->app->make(CloudProvider::class);
        $this->assertInstanceOf(FakeCloudProvider::class, $cloud);

        return $cloud;
    }

    private function start(Server $server): ServerRun
    {
        return $this->app->make(ServerLauncher::class)->start($server, User::factory()->create(), null)->refresh();
    }

    public function test_a_vps_that_is_never_created_fails_after_ten_minutes(): void
    {
        // The queue worker is down: the provision job never runs.
        Queue::fake([ProvisionServerRun::class]);
        // A big world's start may take 54 minutes, but making the VPS still gets 10.
        $server = Server::factory()->create(['slug' => 'atm', 'boot_timeout_minutes' => 90]);
        $run = $this->start($server);
        $this->assertSame(RunStatus::Provisioning, $run->status);

        $this->travel(9)->minutes();
        $this->artisan('servers:watch')->assertSuccessful();
        $this->assertSame(RunStatus::Provisioning, $run->refresh()->status);

        $this->travel(2)->minutes();
        $this->artisan('servers:watch')->assertSuccessful();

        $run->refresh();
        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertNull($run->active_server_id);
        $this->assertStringStartsWith("The VPS wasn't created within 10 minutes of starting.", (string) $run->error);
        Notification::assertSentTimes(ServerAlert::class, 1);

        // If the job runs after all, it makes nothing.
        $this->app->make(ServerLauncher::class)->provision($run);
        $this->assertSame([], $this->cloud()->managedServers());
    }

    public function test_a_vps_that_never_boots_is_deleted_after_ten_minutes(): void
    {
        $run = $this->start(Server::factory()->create(['slug' => 'atm']));
        $this->assertSame(RunStatus::Booting, $run->status);
        $this->assertCount(1, $this->cloud()->managedServers());

        // Hetzner took the order, but the VPS stays "initializing".
        $this->travel(11)->minutes();
        $this->artisan('servers:watch')->assertSuccessful();

        $run->refresh();
        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertStringStartsWith("The VPS didn't boot within 10 minutes of starting, so it was deleted.", (string) $run->error);
        $this->assertSame([], $this->cloud()->managedServers());
        $this->assertSame([], $this->cloud()->managedSshKeys());
    }

    public function test_once_the_vps_runs_the_start_gets_its_whole_boot_timeout(): void
    {
        $run = $this->start(Server::factory()->create(['slug' => 'atm']));
        $this->cloud()->setStatus((int) $run->provider_server_id, 'running');
        $this->app->make(FakeRemoteShell::class)->failMatching('prepare.sh', 75, 'busy');
        $this->artisan('servers:watch')->assertSuccessful();
        $this->assertSame(RunStatus::Starting, $run->refresh()->status);

        $this->travel(15)->minutes();
        $this->artisan('servers:watch')->assertSuccessful();
        $this->assertSame(RunStatus::Starting, $run->refresh()->status, 'Still within 20 minutes.');
    }

    public function test_a_provision_job_that_breaks_fails_the_start_at_once(): void
    {
        $this->app->instance(CloudProvider::class, new class($this->app->make(Repository::class)) extends FakeCloudProvider
        {
            public function createServer(ServerSpec $spec): CloudServer
            {
                throw new RuntimeException('Unexpected reply from the provider');
            }
        });

        try {
            $this->start(Server::factory()->create(['slug' => 'atm']));
        } catch (RuntimeException) {
            // The sync queue rethrows after the job's failed() ran; a worker logs it.
        }

        $run = ServerRun::query()->sole();
        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertNull($run->active_server_id);
        $this->assertSame('Creating the VPS failed: Unexpected reply from the provider', $run->error);
        // Its SSH key went with it.
        $this->assertSame([], $this->cloud()->managedSshKeys());
    }
}
