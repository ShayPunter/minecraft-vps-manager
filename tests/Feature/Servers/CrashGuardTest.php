<?php

namespace Tests\Feature\Servers;

use App\Cloud\CloudProvider;
use App\Cloud\FakeCloudProvider;
use App\Enums\RunStatus;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\ServerRunLog;
use App\Models\User;
use App\Notifications\ServerAlert;
use App\Servers\CloudInit;
use App\Servers\CrashGuard;
use App\Servers\FakeMinecraftProbe;
use App\Servers\FakeRemoteShell;
use App\Servers\MinecraftProbe;
use App\Servers\RemoteShell;
use App\Servers\RunLog;
use App\Servers\ServerLauncher;
use App\Servers\SshKeyPair;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

/**
 * Shay, Nov 29: "I had a crash and it still reports as it being online when its not … if it
 * detects the server isnt running it will re-run the start command on the VPS".
 */
class CrashGuardTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeWorldStorage();
        Notification::fake();
        config(['minecraft.alert_mail' => 'ops@example.com']);
        $this->travelTo(now()->startOfMinute());
    }

    private function probe(): FakeMinecraftProbe
    {
        $probe = $this->app->make(MinecraftProbe::class);
        $this->assertInstanceOf(FakeMinecraftProbe::class, $probe);

        return $probe;
    }

    private function shell(): FakeRemoteShell
    {
        $shell = $this->app->make(RemoteShell::class);
        $this->assertInstanceOf(FakeRemoteShell::class, $shell);

        return $shell;
    }

    private function watch(int $minutes = 1): void
    {
        for ($i = 0; $i < $minutes; $i++) {
            $this->travel(1)->minutes();
            $this->artisan('servers:watch')->assertSuccessful();
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function online(array $attributes = []): ServerRun
    {
        $server = Server::factory()->create(['name' => 'Vanilla', 'slug' => 'vanilla', ...$attributes]);
        $run = $this->app->make(ServerLauncher::class)->start($server, null, null)->refresh();
        $cloud = $this->app->make(CloudProvider::class);
        $this->assertInstanceOf(FakeCloudProvider::class, $cloud);
        $cloud->setStatus((int) $run->provider_server_id, 'running');
        $this->artisan('servers:watch')->assertSuccessful();
        $this->assertSame(RunStatus::Online, $run->refresh()->status);
        $this->shell()->forget();

        return $run;
    }

    /**
     * @return list<string>
     */
    private function commands(): array
    {
        return array_column($this->shell()->commands(), 'command');
    }

    /**
     * @return list<string>
     */
    private function notes(ServerRun $run): array
    {
        return ServerRunLog::query()->where('server_run_id', $run->id)->where('source', 'watchdog')
            // Not the notes about the VPS every start has (#6574).
            ->whereNotLike('line', 'Made a %')->whereNotLike('line', 'The VPS has booted.%')->whereNotLike('line', '%reads it over SSH.')->orderBy('id')->pluck('line')->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function card(?User $viewer = null): array
    {
        $card = null;
        $this->actingAs($viewer ?? User::factory()->admin()->create())->get('/dashboard')
            ->assertInertia(function (AssertableInertia $page) use (&$card): void {
                $card = $page->toArray()['props']['servers'][0];
            });

        return $card;
    }

    public function test_a_server_that_stops_answering_says_not_responding(): void
    {
        $run = $this->online();
        $this->probe()->refuse();

        $this->watch();
        // One missed ping can be a blip: still Online.
        $this->assertNull($this->card()['health']);
        $this->assertSame('Online', $this->card()['status_label']);

        $this->watch();
        $card = $this->card(User::factory()->create());
        $this->assertSame('not_responding', $card['health']);
        $this->assertSame('Not responding', $card['status_label']);
        $this->assertFalse($card['can_view_log'], 'Players get no log link.');
        $this->assertNotNull($run->refresh()->unresponsive_since);
    }

    public function test_minecraft_that_isnt_running_is_started_again_and_recovers(): void
    {
        $run = $this->online(['idle_minutes' => 15]);
        $this->probe()->refuse();
        $this->shell()->unit(active: 'failed', sub: 'failed', result: 'exit-code', exit: '1');

        $this->watch(2);
        $this->assertNotContains(CloudInit::startCommand($run->server), $this->commands(), 'Not before 3 minutes.');

        $this->watch();
        $this->assertContains(CloudInit::startCommand($run->server), $this->commands());
        $this->assertSame(["Started Minecraft again: it wasn't running (systemd: failed, result exit-code, exit status 1)."], $this->notes($run));
        $this->assertSame('restarting', $this->card()['health']);
        $this->assertSame('Restarting Minecraft', $this->card()['status_label']);

        // Back: the card is plain Online again, and the idle countdown starts from now.
        $this->probe()->refuse(false);
        $this->watch();
        $run->refresh();
        $this->assertNull($run->unresponsive_since);
        $this->assertNull($run->restarting_since);
        $this->assertNotNull($run->recovered_at);
        $this->assertSame(['Minecraft answers again.'], array_slice($this->notes($run), -1));
        $this->assertNull($this->card()['health']);
        $this->assertEquals(now()->addMinutes(15), $run->idleStopsAt(15));
    }

    public function test_a_running_minecraft_with_a_dead_port_is_restarted(): void
    {
        $run = $this->online();
        $this->probe()->refuse();
        $this->shell()->unit(listening: false);

        $this->watch(3);

        $this->assertContains(CloudInit::restartCommand($run->server), $this->commands());
        $this->assertSame(["Restarted Minecraft: it hadn't answered for 3 minutes (nothing listens on its port)."], $this->notes($run));
    }

    public function test_a_frozen_minecraft_whose_port_is_open_but_silent_is_restarted(): void
    {
        $run = $this->online();
        $this->probe()->silent();

        $this->watch(3);

        $this->assertContains(CloudInit::restartCommand($run->server), $this->commands());
        $this->assertStringContainsString('its port takes connections but it never answers', $this->notes($run)[0]);
    }

    public function test_a_network_problem_isnt_answered_with_a_restart(): void
    {
        $run = $this->online();
        // The VPS says Minecraft listens, but this app can't connect.
        $this->probe()->refuse();
        $this->shell()->unit(listening: true);

        $this->watch(5);

        $this->assertNotContains(CloudInit::restartCommand($run->server), $this->commands());
        $this->assertNotContains(CloudInit::startCommand($run->server), $this->commands());
        $this->assertCount(1, $this->notes($run), 'Said once, not every minute.');
        $this->assertStringContainsString('looks like a network problem', $this->notes($run)[0]);
        $this->assertSame('not_responding', $this->card()['health']);
    }

    public function test_systemds_own_restart_and_a_fresh_boot_are_left_alone(): void
    {
        $run = $this->online();
        $this->probe()->refuse();
        $this->shell()->unit(active: 'activating', sub: 'auto-restart');

        $this->watch(3);
        $this->assertSame('restarting', $this->card()['health']);

        // Up again but still loading (2 minutes in, under the 10-minute grace).
        $this->shell()->unit(uptime: 120, listening: false);
        $this->watch(2);

        $this->assertNotContains(CloudInit::restartCommand($run->server), $this->commands());
        $this->assertNotContains(CloudInit::startCommand($run->server), $this->commands());
        $this->assertSame([], $this->notes($run));
    }

    public function test_no_idle_stop_while_it_is_coming_back(): void
    {
        $run = $this->online(['idle_minutes' => 5]);
        $this->probe()->refuse();
        $this->shell()->unit(active: 'activating', sub: 'auto-restart');

        $this->watch(8);

        $this->assertSame(RunStatus::Online, $run->refresh()->status);
    }

    public function test_a_server_that_just_crashed_and_was_idle_is_still_stopped(): void
    {
        // Nobody on for its idle minutes, and it stops answering before anything restarts it.
        $run = $this->online(['idle_minutes' => 5]);
        $this->watch(4);
        $this->probe()->refuse();

        $this->watch(2);

        $this->assertSame(RunStatus::Stopped, $run->refresh()->status);
    }

    public function test_a_crash_loop_stops_the_server_and_saves_the_world(): void
    {
        $run = $this->online();
        $this->probe()->setPlayers(2);
        $log = $this->app->make(RunLog::class);

        // systemd restarted it three times within half an hour (its journal says so).
        foreach ([1, 2, 3] as $n) {
            $this->watch(5);
            $log->append($run, 'minecraft', "2026-11-29T18:0{$n}:00+00:00 vps systemd[1]: minecraft-vanilla.service: Scheduled restart job, restart counter is at {$n}.");
        }

        $this->watch();

        $run->refresh();
        $this->assertSame(RunStatus::Stopped, $run->status);
        $this->assertSame('crash_loop', $run->stop_reason);
        $this->assertNotNull($run->saved_world_archive_id, 'The world was saved.');
        // The last crash is the unit's Result, so the stop doesn't insist on a clean one.
        $this->assertContains(CloudInit::stopCommand($run->server, acceptUnclean: true), $this->commands());
        Notification::assertSentTo(new AnonymousNotifiable, ServerAlert::class, fn (ServerAlert $alert) => str_contains($alert->subject, 'Vanilla kept crashing'));

        $card = $this->card();
        $this->assertSame('Stopped after crashes', $card['error_label']);
        $this->assertStringContainsString('crashed and restarted 3 times within 30 minutes', (string) $card['error']);
    }

    public function test_restarts_older_than_the_window_dont_count(): void
    {
        $run = $this->online();
        $this->probe()->setPlayers(2);
        $log = $this->app->make(RunLog::class);
        $log->append($run, 'minecraft', 'systemd[1]: minecraft-vanilla.service: Scheduled restart job, restart counter is at 1.');
        $log->append($run, 'watchdog', CrashGuard::RESTARTED.': it hadn\'t answered for 3 minutes (nothing listens on its port).');
        $this->watch(31);
        $log->append($run, 'minecraft', 'systemd[1]: minecraft-vanilla.service: Scheduled restart job, restart counter is at 2.');

        $this->assertSame(1, $this->app->make(CrashGuard::class)->restartsInWindow($run->refresh()));
        $this->watch();
        $this->assertSame(RunStatus::Online, $run->refresh()->status);
    }

    public function test_the_unit_restarts_after_any_exit(): void
    {
        $userData = CloudInit::for(Server::factory()->create(['slug' => 'vanilla']), SshKeyPair::generate('host-test'));

        $this->assertStringContainsString('Restart=always', base64_decode((string) collect(json_decode(substr($userData, strlen("#cloud-config\n")), true)['write_files'])
            ->firstWhere('path', '/etc/systemd/system/minecraft-vanilla.service')['content']));
    }

    public function test_the_log_page_says_restarting_too(): void
    {
        $run = $this->online();
        $this->probe()->refuse();
        $this->shell()->unit(active: 'activating', sub: 'auto-restart');
        $this->watch(3);

        $this->actingAs(User::factory()->admin()->create())
            ->getJson("/admin/servers/vanilla/log/lines?run={$run->id}&after=0")
            ->assertOk()
            ->assertJsonPath('status_label', 'Restarting Minecraft');
    }
}
