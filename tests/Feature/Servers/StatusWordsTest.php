<?php

namespace Tests\Feature\Servers;

use App\Enums\RunStatus;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\Models\WorldStorageSetting;
use App\Servers\ServerPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

/**
 * What the cards say: plain words for players and guests (#6741), the look and the order of
 * the lists (#6740), and why Start can't work right now (#6742).
 */
class StatusWordsTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeWorldStorage();
        config(['minecraft.max_running' => 9, 'minecraft.guest_starts_per_day' => 2, 'minecraft.guest_free_slots' => 1]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function addRun(Server $server, RunStatus $status, array $attributes = []): ServerRun
    {
        $run = new ServerRun;
        $run->forceFill([
            'server_id' => $server->id,
            'active_server_id' => $status->isActive() ? $server->id : null,
            'status' => $status,
            ...($status->isActive() ? [] : ['ended_at' => now()]),
            ...$attributes,
        ])->save();

        return $run;
    }

    /**
     * @return array<string, mixed>
     */
    private function card(Server $server, ?User $viewer = null): array
    {
        return ServerPresenter::one($server->refresh()->load('activeRun', 'latestRun'), $viewer);
    }

    /**
     * @return array<string, array{RunStatus, string, string, string|null, string}>
     */
    public static function statuses(): array
    {
        return [
            'provisioning' => [RunStatus::Provisioning, 'Creating the VPS', 'Starting', 'Step 1 of 3: getting a machine.', 'moving'],
            'booting' => [RunStatus::Booting, 'Booting', 'Starting', 'Step 2 of 3: setting it up.', 'moving'],
            'starting' => [RunStatus::Starting, 'Starting Minecraft', 'Starting', 'Step 3 of 3: loading the world.', 'moving'],
            'online' => [RunStatus::Online, 'Online', 'Online', null, 'online'],
            'stopping' => [RunStatus::Stopping, 'Stopping', 'Stopping', null, 'moving'],
            'stop failed' => [RunStatus::StopFailed, 'Stop failed (VPS kept)', "Couldn't stop yet", null, 'attention'],
            'stopped' => [RunStatus::Stopped, 'Stopped', 'Stopped', null, 'off'],
        ];
    }

    #[DataProvider('statuses')]
    public function test_friends_get_plain_words_and_admins_the_exact_ones(RunStatus $status, string $admin, string $plain, ?string $progress, string $look): void
    {
        $server = Server::factory()->public()->create();
        $this->addRun($server, $status);

        $asAdmin = $this->card($server, User::factory()->admin()->create());
        $this->assertSame([$admin, null, $look], [$asAdmin['status_label'], $asAdmin['progress'], $asAdmin['look']]);

        foreach ([null, User::factory()->create()] as $viewer) {
            $card = $this->card($server, $viewer);
            $this->assertSame([$plain, $progress, $look], [$card['status_label'], $card['progress'], $card['look']]);
        }
    }

    public function test_the_look_follows_the_health_of_an_online_server(): void
    {
        $server = Server::factory()->create();
        $run = $this->addRun($server, RunStatus::Online, ['unresponsive_since' => now()->subMinutes(2)]);
        $this->assertSame(['Not responding', 'attention'], [$this->card($server)['status_label'], $this->card($server)['look']]);

        $run->restarting_since = now();
        $run->save();
        $this->assertSame(['Restarting Minecraft', 'moving'], [$this->card($server)['status_label'], $this->card($server)['look']]);
    }

    public function test_a_stopped_server_says_why_and_when_without_names(): void
    {
        $this->freezeSecond();
        $server = Server::factory()->create();
        $this->assertNull($this->card($server)['last_stop'], 'Never started.');

        $archive = new WorldArchive;
        $archive->forceFill(['server_id' => $server->id, 'path' => 'x/world.zip', 'size' => 1, 'source' => 'save'])->save();
        $admin = User::factory()->admin()->create(['name' => 'Somebody Secret']);
        $run = $this->addRun($server, RunStatus::Stopped, ['stop_reason' => 'admin', 'started_by' => $admin->id, 'saved_world_archive_id' => $archive->id]);

        $card = $this->card($server);
        $this->assertSame(['reason' => 'admin', 'at' => now()->toIso8601String(), 'saved' => true], $card['last_stop']);
        $this->assertStringNotContainsString('Somebody Secret', (string) json_encode($card));

        $run->forceFill(['stop_reason' => 'idle', 'saved_world_archive_id' => null])->save();
        $this->assertSame(['reason' => 'idle', 'at' => now()->toIso8601String(), 'saved' => false], $this->card($server)['last_stop']);

        $run->forceFill(['stop_reason' => 'retry'])->save();
        $this->assertSame('other', $this->card($server)['last_stop']['reason'] ?? null);

        // Running again: the last stop is old news.
        $this->addRun($server, RunStatus::Booting);
        $this->assertNull($this->card($server)['last_stop']);
    }

    public function test_after_a_failure_friends_get_the_next_step_and_never_the_details(): void
    {
        $secret = ['error' => 'sftp://u123@storage.example.com said no (203.0.113.9)'];
        $cases = [
            [RunStatus::Failed, ['stop_reason' => 'boot_timeout'], "It didn't start. You can try once more. If it fails again, tell an admin."],
            [RunStatus::Failed, ['stop_reason' => 'admin'], 'It was stopped before it was ready. You can start it again.'],
            [RunStatus::StopFailed, ['stop_reason' => 'idle'], "It's still saving. The app tries again every 10 minutes."],
            [RunStatus::Stopped, ['stop_reason' => 'crash_loop'], 'It kept crashing, so it was stopped. You can try once more. If it fails again, tell an admin.'],
            [RunStatus::Stopped, ['stop_reason' => 'vps_gone'], 'It stopped without saving, so the world is as it was before that. You can start it again.'],
        ];
        $admin = User::factory()->admin()->create();

        foreach ($cases as [$status, $attributes, $expected]) {
            $server = Server::factory()->create();
            $this->addRun($server, $status, [...$attributes, ...$secret]);

            foreach ([null, User::factory()->create()] as $viewer) {
                $card = $this->card($server, $viewer);
                $this->assertSame([$expected, null, null], [$card['error'], $card['error_label'], $card['last_stop']]);
                $this->assertStringNotContainsString('storage.example.com', (string) json_encode($card));
            }

            $this->assertSame($secret['error'], $this->card($server, $admin)['error']);
            $this->assertNotNull($this->card($server, $admin)['error_label']);
        }
    }

    public function test_the_lists_put_what_is_on_first_then_whats_coming_then_trouble(): void
    {
        foreach (['A off' => null, 'B trouble' => RunStatus::StopFailed, 'C coming' => RunStatus::Booting, 'D on' => RunStatus::Online, 'E off' => RunStatus::Stopped, 'F on' => RunStatus::Online] as $name => $status) {
            $server = Server::factory()->create(['name' => $name]);

            if ($status !== null) {
                $this->addRun($server, $status);
            }
        }

        $this->actingAs(User::factory()->admin()->create());

        foreach (['/dashboard', '/admin/servers'] as $url) {
            $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page
                ->where('servers', fn ($servers): bool => collect($servers)->pluck('name')->all() === ['D on', 'F on', 'C coming', 'B trouble', 'A off', 'E off']));
        }
    }

    public function test_the_card_says_beforehand_why_start_cannot_work(): void
    {
        config(['minecraft.max_running' => 3]);
        $server = Server::factory()->public()->create();
        $player = User::factory()->create();
        $this->assertNull($this->card($server)['start_blocked']);

        // Guests: the day's budget, for this server only.
        $this->addRun($server, RunStatus::Stopped);
        $this->addRun($server, RunStatus::Failed);
        $this->assertSame(['reason' => 'Guests have started it 2 times today, the most allowed.', 'login' => true], $this->card($server)['start_blocked']);
        $this->assertNull($this->card(Server::factory()->public()->create())['start_blocked']);
        $this->assertNull($this->card($server, $player)['start_blocked']);

        // Guests: the slot kept for signed-in players.
        $fresh = Server::factory()->public()->create();
        $this->addRun(Server::factory()->create(), RunStatus::Online);
        $this->addRun(Server::factory()->create(), RunStatus::Online);
        $this->assertSame(['reason' => 'The last free server slot is kept for people who are logged in.', 'login' => true], $this->card($fresh)['start_blocked']);
        $this->assertNull($this->card($fresh, $player)['start_blocked']);

        // Everyone: all slots in use.
        $busy = Server::factory()->create();
        $this->addRun($busy, RunStatus::Online);

        foreach ([null, $player, User::factory()->admin()->create()] as $viewer) {
            $this->assertSame(['reason' => 'All 3 server slots are in use. You can start it when another server has stopped.', 'login' => false], $this->card($fresh, $viewer)['start_blocked']);
        }

        // One that's running has nothing to say about it.
        $this->assertNull($this->card($busy)['start_blocked']);

        // Everyone: no world storage, in words that fit who's reading.
        WorldStorageSetting::query()->delete();
        $this->assertSame("Servers can't be started yet. Ask an admin.", $this->card($fresh)['start_blocked']['reason'] ?? null);
        $this->assertStringContainsString('Admin → World storage', (string) ($this->card($fresh, User::factory()->admin()->create())['start_blocked']['reason'] ?? null));
    }

    public function test_the_limits_cost_a_page_the_same_few_queries_however_many_servers_it_has(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            ServerPresenter::list(Server::query());

            return collect(DB::getQueryLog())->filter(fn (array $query): bool => ! str_contains($query['query'], 'online_at'))->count();
        };

        Server::factory()->count(2)->create();
        $few = $count();
        Server::factory()->count(6)->create();

        $this->assertSame($few, $count());
    }

    public function test_log_in_on_a_share_page_comes_back_to_it(): void
    {
        $server = Server::factory()->linkOnly()->create();
        $player = User::factory()->create();
        $path = '/s/'.(string) $server->share_token;

        $this->get($path.'/login')->assertRedirect('/login')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->post('/login', ['email' => $player->email, 'password' => 'password'])->assertRedirect(url($path));

        $this->get('/s/'.str_repeat('a', 40).'/login')->assertNotFound();
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function games(): array
    {
        return [
            'paper' => [['software' => 'paper', 'minecraft_version' => '26.2'], ['label' => 'Java Edition · Paper 26.2', 'version' => '26.2', 'kind' => 'paper', 'pack' => null]],
            'modrinth' => [['software' => 'modrinth', 'modrinth_title' => 'Cobble Pack', 'minecraft_version' => '1.21.1'], ['label' => 'Java Edition · Cobble Pack', 'version' => '1.21.1', 'kind' => 'pack', 'pack' => 'Cobble Pack']],
            'pack url' => [['software' => 'pack_url', 'pack_url' => 'https://example.com/secret-pack.zip'], ['label' => 'Java Edition · modpack', 'version' => null, 'kind' => 'pack', 'pack' => null]],
            'custom' => [['software' => 'custom'], ['label' => 'Java Edition', 'version' => null, 'kind' => 'custom', 'pack' => null]],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $game
     */
    #[DataProvider('games')]
    public function test_every_card_says_what_to_join_with(array $attributes, array $game): void
    {
        $server = Server::factory()->public()->create($attributes);
        $card = $this->card($server);

        $this->assertSame($game, $card['game']);
        $this->assertStringNotContainsString('secret-pack', (string) json_encode($card));
    }

    public function test_a_running_update_shows_the_version_it_runs(): void
    {
        $server = Server::factory()->create(['software' => 'vanilla', 'minecraft_version' => '26.2']);
        $this->addRun($server, RunStatus::Online, ['update_to' => '26.3', 'update_software' => 'paper']);

        $this->assertSame('Java Edition · Paper 26.3', $this->card($server)['game']['label']);
    }

    public function test_players_and_share_pages_read_about_a_whitelist_but_not_the_home_page(): void
    {
        $archived = function (Server $server, ?array $files): void {
            $archive = new WorldArchive;
            $archive->forceFill(['server_id' => $server->id, 'path' => "{$server->slug}/w.zip", 'size' => 1, 'source' => 'save', 'files' => $files])->save();
            $server->forceFill(['current_world_archive_id' => $archive->id])->save();
        };

        Server::factory()->public()->create(['name' => 'A set in the app', 'properties' => ['white-list' => 'true']]);
        $world = Server::factory()->public()->create(['name' => 'B set in the world']);
        $archived($world, ['server.properties' => "motd=Hi\nwhite-list=true\n"]);
        $undone = Server::factory()->public()->create(['name' => 'C set in the world, turned off in the app', 'properties' => ['white-list' => 'false']]);
        $archived($undone, ['server.properties' => "white-list=true\n"]);
        $unknown = Server::factory()->public()->create(['name' => 'D not known yet']);
        $archived($unknown, null);
        Server::factory()->public()->create(['name' => 'E never set']);
        $shared = Server::factory()->linkOnly()->create(['name' => 'F link', 'properties' => ['white-list' => 'true']]);

        $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->has('servers', 5)
            ->where('servers', fn ($servers): bool => collect($servers)->pluck('whitelist')->unique()->all() === [null]));
        $this->get('/s/'.(string) $shared->share_token)->assertInertia(fn (AssertableInertia $page) => $page->where('server.whitelist', true));

        // Twice: read from the worlds, then from the cache.
        foreach ([1, 2] as $time) {
            $this->actingAs(User::factory()->create())->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
                ->where('servers', fn ($servers): bool => collect($servers)->pluck('whitelist')->all() === [true, true, false, false, false]));
        }

        // An import's files are only known after its first start: not remembered as "off".
        WorldArchive::query()->whereKey($unknown->current_world_archive_id)->update(['files' => json_encode(['server.properties' => 'white-list=true'])]);
        $this->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->where('servers.3.whitelist', true));
    }

    public function test_a_modpacks_first_start_and_a_failed_one_are_marked(): void
    {
        $pack = Server::factory()->public()->create(['name' => 'Big Pack', 'slug' => 'big-pack', 'eula_accepted_at' => now(), 'software' => 'modrinth', 'modrinth_title' => 'Cobble Pack']);
        $this->assertTrue($this->card($pack)['installs_pack']);
        $this->assertFalse($this->card($pack)['start_failed']);
        $this->assertFalse($this->card(Server::factory()->create(['software' => 'paper']))['installs_pack']);

        $this->post('/servers/big-pack/start')
            ->assertInertiaFlash('toast.message', 'Starting Big Pack. The first start of a modpack can take up to an hour.');

        $failed = Server::factory()->create();
        $this->addRun($failed, RunStatus::Failed);
        $this->assertTrue($this->card($failed)['start_failed']);
    }

    public function test_the_start_message_has_the_same_time_as_the_card(): void
    {
        $server = Server::factory()->public()->create(['name' => 'Open World', 'slug' => 'open-world']);
        $this->addRun($server, RunStatus::Stopped, ['created_at' => now()->subSeconds(200), 'online_at' => now()]);

        $this->post('/servers/open-world/start')
            ->assertInertiaFlash('toast.message', 'Starting Open World. Usually ready in about 3 min.');
    }
}
