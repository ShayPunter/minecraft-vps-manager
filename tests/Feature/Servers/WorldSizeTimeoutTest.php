<?php

namespace Tests\Feature\Servers;

use App\Cloud\CloudProvider;
use App\Cloud\FakeCloudProvider;
use App\Enums\RunStatus;
use App\Jobs\PrepareServerRun;
use App\Jobs\StopServerRun;
use App\Minecraft\Software;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Servers\FakeRemoteShell;
use App\Servers\RemoteShell;
use App\Servers\ServerLauncher;
use App\Servers\WorldSync;
use App\WorldStorage\Archives;
use App\WorldStorage\WorldStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

/**
 * A big saved world takes longer to download and unpack (Shay, Nov 29: "a 17GB server will
 * take longer to download compared to a 2GB server"), so both the watchdog's boot timeout
 * and prepare.sh's own limit grow by minecraft.world_minutes_per_gb per started GB. So does
 * save.sh's limit on a stop, by the world the server last saved.
 */
class WorldSizeTimeoutTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeWorldStorage();
        Notification::fake();
    }

    private function shell(): FakeRemoteShell
    {
        $shell = $this->app->make(RemoteShell::class);
        $this->assertInstanceOf(FakeRemoteShell::class, $shell);

        return $shell;
    }

    /**
     * A server whose current world is recorded as $size bytes (the fake storage holds a few).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function serverWithWorld(int $size, array $attributes = []): Server
    {
        $server = Server::factory()->create($attributes);
        $archives = $this->app->make(Archives::class);
        $path = $archives->newPath($server, 'upload.zip');
        $this->app->make(WorldStorage::class)->disk()->put($path, 'a saved world');
        $archives->record($server, $path, $size, hash('sha256', 'a saved world'), 'upload');

        return $server->refresh();
    }

    /** The fake VPS is up, so the run waits on prepare.sh (Starting), not on the VPS. */
    private function bootVps(ServerRun ...$runs): void
    {
        $cloud = $this->app->make(CloudProvider::class);
        $this->assertInstanceOf(FakeCloudProvider::class, $cloud);

        foreach ($runs as $run) {
            $cloud->setStatus((int) $run->provider_server_id, 'running');
        }

        $this->artisan('servers:watch')->assertSuccessful();
    }

    private function startAndBoot(Server $server): ServerRun
    {
        $run = $this->app->make(ServerLauncher::class)->start($server, User::factory()->create(), null)->refresh();
        $cloud = $this->app->make(CloudProvider::class);
        $this->assertInstanceOf(FakeCloudProvider::class, $cloud);
        $cloud->setStatus((int) $run->provider_server_id, 'running');
        $this->artisan('servers:watch')->assertSuccessful();

        return $run->refresh();
    }

    private function prepareTimeout(): int
    {
        $index = array_search(WorldSync::PREPARE_COMMAND, array_column($this->shell()->commands(), 'command'), true);
        $this->assertIsInt($index, 'prepare.sh ran.');

        return $this->shell()->timeouts()[$index];
    }

    public function test_every_started_gb_of_world_adds_two_minutes(): void
    {
        $this->assertSame(20, Server::factory()->create(['slug' => 'fresh'])->bootTimeoutMinutes());
        $this->assertSame(22, $this->serverWithWorld(150_000_000, ['slug' => 'small'])->bootTimeoutMinutes());
        $this->assertSame(24, $this->serverWithWorld(2_000_000_000, ['slug' => 'two'])->bootTimeoutMinutes());
        $this->assertSame(54, $this->serverWithWorld(17_000_000_000, ['slug' => 'big'])->bootTimeoutMinutes());
        // Never past the 3 hour cap a hanging start may cost.
        $this->assertSame(180, $this->serverWithWorld(500_000_000_000, ['slug' => 'huge'])->bootTimeoutMinutes());

        // A pack server with a saved world doesn't reinstall: the plain base plus its world.
        $pack = $this->serverWithWorld(3_000_000_000, ['slug' => 'pack', 'software' => Software::PackUrl, 'pack_url' => 'https://example.com/pack.zip']);
        $this->assertSame(26, $pack->bootTimeoutMinutes());

        // The admin's own value still wins, either way.
        $this->assertSame(30, $this->serverWithWorld(17_000_000_000, ['slug' => 'own', 'boot_timeout_minutes' => 30])->bootTimeoutMinutes());
    }

    public function test_the_edit_page_says_what_this_server_gets(): void
    {
        $this->serverWithWorld(17_000_000_000, ['slug' => 'big']);

        $this->actingAs(User::factory()->admin()->create())->get('/admin/servers/big/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('bootTimeouts.per_gb', 2)
                ->where('bootTimeouts.server_default', 54));
    }

    public function test_the_watchdog_waits_longer_for_a_big_world(): void
    {
        $big = $this->serverWithWorld(17_000_000_000, ['slug' => 'big']);
        $small = $this->serverWithWorld(2_000_000_000, ['slug' => 'small']);
        $this->shell()->failMatching('prepare.sh', 75, 'still downloading'); // busy: never set up
        $bigRun = $this->app->make(ServerLauncher::class)->start($big, User::factory()->create(), null)->refresh();
        $smallRun = $this->app->make(ServerLauncher::class)->start($small, User::factory()->create(), null)->refresh();
        $this->bootVps($bigRun, $smallRun);

        $this->travel(25)->minutes();
        $this->artisan('servers:watch')->assertSuccessful();
        $this->assertSame(RunStatus::Failed, $smallRun->refresh()->status);
        $this->assertStringContainsString('within 24 minutes', (string) $smallRun->error);
        $this->assertNotSame(RunStatus::Failed, $bigRun->refresh()->status);

        $this->travel(28)->minutes();
        $this->artisan('servers:watch')->assertSuccessful();
        $this->assertNotSame(RunStatus::Failed, $bigRun->refresh()->status, 'Still inside 54 minutes at 53.');

        $this->travel(2)->minutes();
        $this->artisan('servers:watch')->assertSuccessful();
        $bigRun->refresh();
        $this->assertSame(RunStatus::Failed, $bigRun->status);
        $this->assertStringContainsString('within 54 minutes', (string) $bigRun->error);
    }

    public function test_prepare_gets_the_worlds_minutes_too(): void
    {
        $this->startAndBoot($this->serverWithWorld(17_000_000_000, ['slug' => 'big']));

        // 20 minutes plus 34 for the world.
        $this->assertSame(1200 + 34 * 60, $this->prepareTimeout());
    }

    public function test_a_longer_own_timeout_also_gives_prepare_longer(): void
    {
        $this->startAndBoot($this->serverWithWorld(2_000_000_000, ['slug' => 'own', 'boot_timeout_minutes' => 90]));

        $this->assertSame(90 * 60, $this->prepareTimeout());
    }

    public function test_a_shorter_own_timeout_leaves_prepare_its_own_limit(): void
    {
        // The watchdog ends the start at 10 minutes; prepare.sh keeps 20 + 4.
        $this->startAndBoot($this->serverWithWorld(2_000_000_000, ['slug' => 'quick', 'boot_timeout_minutes' => 10]));

        $this->assertSame(1200 + 4 * 60, $this->prepareTimeout());
    }

    public function test_prepare_never_runs_past_the_cap(): void
    {
        $this->startAndBoot($this->serverWithWorld(500_000_000_000, ['slug' => 'huge']));

        $this->assertSame(180 * 60, $this->prepareTimeout());
        // The job outlives it, and the queue doesn't hand the job out again meanwhile.
        $job = new PrepareServerRun(1);
        $this->assertGreaterThan(180 * 60, $job->timeout);
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), $job->timeout);
    }

    private function online(Server $server): ServerRun
    {
        $run = $this->startAndBoot($server);
        $this->assertSame(RunStatus::Online, $run->status);
        $this->shell()->forget();

        return $run;
    }

    private function saveTimeout(): int
    {
        foreach ($this->shell()->commands() as $index => $command) {
            if (str_starts_with($command['command'], WorldSync::SAVE_COMMAND)) {
                return $this->shell()->timeouts()[$index];
            }
        }

        $this->fail('save.sh never ran.');
    }

    public function test_a_stop_gives_save_the_worlds_minutes_too(): void
    {
        $this->assertSame(2400, Server::factory()->create(['slug' => 'fresh'])->saveTimeoutSeconds());

        $run = $this->online($this->serverWithWorld(17_000_000_000, ['slug' => 'big']));
        $this->app->make(ServerLauncher::class)->requestStop($run, 'test');

        $this->assertSame(RunStatus::Stopped, $run->refresh()->status);
        // 40 minutes plus 34 for the world it started from.
        $this->assertSame(2400 + 34 * 60, $this->saveTimeout());
    }

    public function test_a_big_worlds_stop_isnt_called_stuck_while_it_may_still_be_saving(): void
    {
        $run = $this->online($this->serverWithWorld(17_000_000_000, ['slug' => 'big']));
        $run->status = RunStatus::Stopping;
        $run->save();

        // 74 minutes for save.sh, plus the 15-minute margin.
        $this->assertSame(89, $run->server->stuckStopMinutes());
        $this->travel(88)->minutes();
        $this->artisan('servers:sweep')->assertSuccessful();
        $this->assertSame(RunStatus::Stopping, $run->refresh()->status, 'Still within 89 minutes.');

        $this->travel(2)->minutes();
        $this->artisan('servers:sweep')->assertSuccessful();
        // Marked stop_failed, then retried in the same sweep, which works.
        $this->assertSame(RunStatus::Stopped, $run->refresh()->status);
    }

    public function test_save_never_runs_past_its_cap_and_the_job_and_sweep_wait_for_it(): void
    {
        $server = $this->serverWithWorld(500_000_000_000, ['slug' => 'huge']);
        $this->assertSame(180 * 60, $server->saveTimeoutSeconds());
        $this->assertSame(195, $server->stuckStopMinutes());

        $job = new StopServerRun(1);
        // The SSH stop (360 s) plus the longest save fit in the job...
        $this->assertGreaterThan(360 + 180 * 60, $job->timeout);
        // ...the sweep doesn't call it stuck before the job could end, and the queue doesn't
        // hand it out again meanwhile.
        $this->assertLessThan(195 * 60, $job->timeout);
        $this->assertLessThan((int) config('queue.connections.database.retry_after'), $job->timeout);
    }
}
