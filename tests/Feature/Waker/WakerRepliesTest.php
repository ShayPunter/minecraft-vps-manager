<?php

namespace Tests\Feature\Waker;

use App\Enums\RunStatus;
use App\Enums\Visibility;
use App\Models\DnsSetting;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Models\WorldArchive;
use App\Servers\GuestStarts;
use App\Servers\ServerLauncher;
use App\Servers\Whitelists;
use App\Waker\Favicons;
use App\Waker\WakerReplies;
use App\WorldStorage\Links\FakeLinkFetcher;
use App\WorldStorage\Links\LinkDownload;
use App\WorldStorage\Links\LinkFetcher;
use App\WorldStorage\WorldStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

/**
 * What the waker tells players (#5620): the server-list entry and what a join does.
 */
class WakerRepliesTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    private const IP = '198.51.100.7';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeWorldStorage();

        $row = new DnsSetting;
        $row->domain = 'example.com';
        $row->zone_id = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $row->api_token = 'cf-token-123';
        $row->waker_ipv4 = '198.51.100.10';
        $row->save();

        config(['app.url' => 'https://mc.example.com']);
    }

    private function replies(): WakerReplies
    {
        return $this->app->make(WakerReplies::class);
    }

    /**
     * @param  array<string, mixed>  $with
     */
    private function server(bool $wake = true, Visibility $visibility = Visibility::Public, array $with = []): Server
    {
        return Server::factory()->create(['name' => 'ATM9', 'slug' => 'atm9', 'subdomain' => 'atm9', 'wake_on_join' => $wake, 'visibility' => $visibility, ...$with]);
    }

    /** A start by a join earlier today that has ended. */
    private function endedJoinStart(Server $server): void
    {
        $run = new ServerRun;
        $run->server_id = $server->id;
        $run->status = RunStatus::Stopped;
        $run->started_by_join = true;
        $run->ended_at = now();
        $run->save();
    }

    /**
     * An ended run two days ago (so it isn't one of today's guest starts) that took $seconds to come online.
     */
    private function pastRun(Server $server, int $seconds): void
    {
        $run = new ServerRun;
        $run->server_id = $server->id;
        $run->status = RunStatus::Stopped;
        $run->created_at = now()->subDays(2);
        $run->online_at = now()->subDays(2)->addSeconds($seconds);
        $run->ended_at = now()->subDays(2)->addHour();
        $run->started_by = User::factory()->create()->id;
        $run->world_archive_id = 1;
        $run->save();
    }

    private function activeRun(Server $server, RunStatus $status, ?string $dnsRecordId = null, int $startedSecondsAgo = 60): ServerRun
    {
        $run = new ServerRun;
        $run->server_id = $server->id;
        $run->active_server_id = $server->id;
        $run->status = $status;
        $run->ipv4 = '203.0.113.5';
        $run->dns_record_id = $dnsRecordId;
        $run->created_at = now()->subSeconds($startedSecondsAgo);
        $run->save();

        return $run;
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private static function line(array $status): string
    {
        return $status['description']['extra'][0]['text'];
    }

    public function test_a_sleeping_server_shows_its_name_and_join_to_start_it(): void
    {
        $server = $this->server();

        $status = $this->replies()->status('atm9.example.com');

        $this->assertSame(['name' => 'Asleep', 'protocol' => -1], $status['version']);
        $this->assertSame('ATM9', $status['description']['text']);
        $this->assertSame("\nAsleep. Join to start it.", self::line($status));
        $this->assertSame(0, $status['players']['online']);
        $this->assertArrayNotHasKey('favicon', $status);

        // With history: how long a start usually takes.
        $this->pastRun($server, 170);
        $this->assertSame("\nAsleep. Join to start it (ready in about 3 min).", self::line($this->replies()->status('atm9.example.com')));

        // A ping never starts it.
        $this->assertFalse($server->activeRun()->exists());
    }

    public function test_the_entry_follows_the_run(): void
    {
        $server = $this->server();
        $this->pastRun($server, 300);

        $run = $this->activeRun($server, RunStatus::Booting, startedSecondsAgo: 120);
        $status = $this->replies()->status('atm9.example.com');
        $this->assertSame('Starting', $status['version']['name']);
        $this->assertSame("\nStarting: about 3 min left.", self::line($status));

        $run->created_at = now()->subMinutes(6);
        $run->save();
        $this->assertSame("\nStarting: any moment now.", self::line($this->replies()->status('atm9.example.com')));

        $run->status = RunStatus::Online;
        $run->save();
        $this->assertSame("\nUp at 203.0.113.5. Join that address.", self::line($this->replies()->status('atm9.example.com')));

        $run->dns_record_id = 'rec-1';
        $run->save();
        $this->assertSame('Online', $this->replies()->status('atm9.example.com')['version']['name']);
        $this->assertSame("\nIt's up! Refresh in a minute to see it.", self::line($this->replies()->status('atm9.example.com')));

        $run->status = RunStatus::Stopping;
        $run->save();
        $this->assertSame('Stopping', $this->replies()->status('atm9.example.com')['version']['name']);
    }

    public function test_unknown_addresses_get_a_plain_entry(): void
    {
        $this->server();

        foreach (['198.51.100.10', 'other.example.com', 'example.com', 'atm9.example.org', ''] as $host) {
            $status = $this->replies()->status($host);
            $this->assertSame('No server here', $status['version']['name'], $host);
            $this->assertSame('Nothing at this address', $status['description']['text']);
            $this->assertSame('There is no server at this address.', $this->replies()->join($host, 'Steve', self::IP));
        }

        $this->assertSame(0, ServerRun::query()->count());
    }

    public function test_a_join_starts_it(): void
    {
        $server = $this->server();
        $this->pastRun($server, 240);
        Log::spy();

        $message = $this->replies()->join('atm9.example.com', 'Steve', self::IP);

        $this->assertSame("Starting ATM9 for you! It's usually ready in about 4 min: join again then.", $message);
        $run = $server->activeRun()->sole();
        $this->assertNull($run->started_by);
        $this->assertTrue($run->started_by_join);
        $this->assertSame(self::IP, $run->started_from_ip);
        // Not a guest start: the website's guest budget is untouched (#5818).
        $this->assertSame(0, GuestStarts::usedToday($server));
        Log::shouldHaveReceived('info')->withArgs(fn (string $m, array $c = []): bool => $m === 'Server started by a join'
            && $c === ['server' => 'atm9', 'player' => 'Steve', 'ip' => self::IP]);

        // Joining again doesn't start a second one.
        $this->assertStringStartsWith('ATM9 is starting: about', $this->replies()->join('atm9.example.com', 'Alex', '198.51.100.8'));
        $this->assertSame(2, ServerRun::query()->count());
    }

    /**
     * #7200: a stranger could start a paid server again after every idle stop, all day.
     */
    public function test_joins_have_their_own_daily_limit(): void
    {
        config(['minecraft.join_starts_per_day' => 2, 'minecraft.guest_starts_per_day' => 0]);
        $this->travelTo(now()->setTime(12, 0));
        $server = $this->server();
        $this->endedJoinStart($server);

        // The website's guest budget (0 here) has nothing to do with it (#5818).
        $this->assertSame('Starting ATM9 for you! Join again in a few minutes.', $this->replies()->join('atm9.example.com', 'Steve', self::IP));
        ServerRun::query()->update(['active_server_id' => null, 'status' => RunStatus::Stopped, 'ended_at' => now()]);

        // Another address doesn't get around it.
        $this->assertSame("ATM9 can't start: It can't be started by joining any more today. Start it on the website.",
            $this->replies()->join('atm9.example.com', 'Steve', '198.51.100.99'));
        $this->assertSame(2, ServerRun::query()->count());

        // Someone signed in still can, and tomorrow a join can too.
        app(ServerLauncher::class)->start($server, User::factory()->create(), self::IP);
        ServerRun::query()->update(['active_server_id' => null, 'status' => RunStatus::Stopped, 'ended_at' => now()]);
        $this->travel(1)->days();
        $this->assertStringStartsWith('Starting ATM9', $this->replies()->join('atm9.example.com', 'Steve', self::IP));
    }

    public function test_a_limit_of_none_turns_starts_by_joining_off(): void
    {
        config(['minecraft.join_starts_per_day' => 0]);
        $this->server();

        $this->assertSame("ATM9 can't start: It can't be started by joining. Start it on the website.", $this->replies()->join('atm9.example.com', 'Steve', self::IP));
        $this->assertSame(0, ServerRun::query()->count());
    }

    public function test_a_join_leaves_a_slot_for_signed_in_players(): void
    {
        config(['minecraft.max_running' => 2, 'minecraft.guest_free_slots' => 1]);
        $this->activeRun(Server::factory()->create(['name' => 'Other', 'slug' => 'other']), RunStatus::Online);
        $server = $this->server();

        $this->assertStringContainsString('The last free server slot is kept for people who sign in', $this->replies()->join('atm9.example.com', 'Steve', self::IP));
        $this->assertFalse($server->activeRun()->exists());

        config(['minecraft.guest_free_slots' => 0]);
        $this->assertStringStartsWith('Starting ATM9', $this->replies()->join('atm9.example.com', 'Steve', self::IP));

        // The cap still holds.
        Server::factory()->create(['name' => 'Third', 'slug' => 'third', 'subdomain' => 'third', 'wake_on_join' => true, 'visibility' => Visibility::Public]);
        $this->assertSame("Third can't start: 2 servers are already running, the most allowed at once. Try again when one has stopped.", $this->replies()->join('third.example.com', 'Steve', '198.51.100.9'));
    }

    public function test_with_the_whitelist_on_only_names_on_it_start_the_server(): void
    {
        $server = $this->server(with: [
            'properties' => ['white-list' => 'true'],
            'whitelist' => [['uuid' => '00000000-0000-0000-0000-000000000001', 'name' => 'Steve']],
            'ops' => [['uuid' => '00000000-0000-0000-0000-000000000002', 'name' => 'Boss', 'level' => 4]],
        ]);

        foreach (['Stranger', null, ''] as $player) {
            $this->assertSame("You aren't on this server's whitelist, so joining doesn't start it.", $this->replies()->join('atm9.example.com', $player, self::IP));
        }

        $this->assertSame(0, ServerRun::query()->count());
        // Ops get in without being on it, as in Minecraft.
        $this->assertTrue(Whitelists::lets($server, 'boss'));
        $this->assertStringStartsWith('Starting ATM9', $this->replies()->join('atm9.example.com', 'steve', self::IP));
    }

    public function test_the_whitelist_of_the_saved_world_counts_too(): void
    {
        $server = $this->server();
        $archive = new WorldArchive;
        $archive->server_id = $server->id;
        $archive->path = 'atm9/a.zip';
        $archive->size = 1;
        $archive->source = 'upload';
        $archive->files = [
            'server.properties' => "white-list=true\n",
            'whitelist.json' => '[{"uuid":"00000000-0000-0000-0000-000000000001","name":"Alex"}]',
        ];
        $archive->save();
        $server->current_world_archive_id = $archive->id;
        $server->save();

        $this->assertTrue(Whitelists::lets($server, 'Alex'));
        $this->assertFalse(Whitelists::lets($server, 'Steve'));

        // Not on, or not known what's in the world yet: nobody is turned away here.
        $server->properties = ['white-list' => 'false'];
        $this->assertTrue(Whitelists::lets($server, 'Steve'));
        $server->properties = ['white-list' => 'true'];
        $archive->files = null;
        $archive->save();
        $this->assertTrue(Whitelists::lets($server, 'Steve'));
    }

    /**
     * #7200: whoever guesses the address learns nothing about a server the website hides.
     */
    public function test_a_private_or_link_only_server_isnt_named_and_shows_no_ip(): void
    {
        config(['minecraft.max_running' => 5]);

        foreach ([Visibility::Private, Visibility::Link] as $visibility) {
            $server = $this->server(visibility: $visibility);
            $this->pastRun($server, 170);
            $asleep = $this->replies()->status('atm9.example.com');
            $this->assertSame('Private server', $asleep['description']['text']);
            $this->assertSame("\nJoin to start it, or see how it is on the website.", self::line($asleep));

            $said = [$this->replies()->join('atm9.example.com', 'Steve', self::IP)];
            $this->assertStringStartsWith('Starting this server for you!', $said[0]);
            $run = $server->activeRun()->sole();
            $run->ipv4 = '203.0.113.5';
            $run->dns_record_id = null;

            foreach ([RunStatus::Booting, RunStatus::Online, RunStatus::Stopping] as $status) {
                $run->status = $status;
                $run->save();
                // The entry is the same whatever it's doing.
                $this->assertSame($asleep, $this->replies()->status('atm9.example.com'));
                $said[] = $this->replies()->join('atm9.example.com', 'Steve', self::IP);
            }

            $this->assertSame('This server is up. Its address is on the website: https://mc.example.com', $said[2]);
            $run->delete();
            config(['minecraft.join_starts_per_day' => 0]);
            $said[] = $this->replies()->join('atm9.example.com', 'Steve', self::IP);
            $this->assertSame("This server can't start right now. See why on the website: https://mc.example.com", $said[4]);
            config(['minecraft.join_starts_per_day' => 10]);

            $this->assertStringNotContainsString('ATM9', implode(' ', $said));
            $this->assertStringNotContainsString('203.0.113.5', implode(' ', $said));
            ServerRun::query()->delete();
            $server->delete();
        }
    }

    public function test_joins_from_one_address_are_limited(): void
    {
        config(['minecraft.max_running' => 0]);
        $this->server();

        for ($i = 0; $i < WakerReplies::STARTS_PER_MINUTE; $i++) {
            $this->assertStringContainsString("can't start", $this->replies()->join('atm9.example.com', 'Steve', self::IP));
        }

        $this->assertSame('Too many tries. Wait a minute and join again.', $this->replies()->join('atm9.example.com', 'Steve', self::IP));

        // An IPv6 network counts as one address (#8379).
        for ($i = 1; $i <= WakerReplies::STARTS_PER_MINUTE; $i++) {
            $this->assertStringContainsString("can't start", $this->replies()->join('atm9.example.com', 'Steve', "2001:db8:1:2::{$i}"));
        }

        $this->assertSame('Too many tries. Wait a minute and join again.', $this->replies()->join('atm9.example.com', 'Steve', '2001:db8:1:2:ffff::1'));
        $this->assertStringContainsString("can't start", $this->replies()->join('atm9.example.com', 'Steve', '2001:db8:1:3::1'));
        // Another address isn't held up.
        $this->assertStringContainsString("can't start", $this->replies()->join('atm9.example.com', 'Steve', '198.51.100.8'));
    }

    public function test_a_server_that_doesnt_wake_on_join_isnt_known_here(): void
    {
        $this->server(wake: false);

        $this->assertSame('No server here', $this->replies()->status('atm9.example.com')['version']['name']);
        $this->assertSame('There is no server at this address.', $this->replies()->join('atm9.example.com', 'Steve', self::IP));
        $this->assertSame(0, ServerRun::query()->count());
    }

    public function test_joins_while_it_runs_or_stops_say_what_to_do(): void
    {
        $server = $this->server();
        $run = $this->activeRun($server, RunStatus::Online);

        $this->assertSame('ATM9 is up at 203.0.113.5. Join that address.', $this->replies()->join('atm9.example.com', 'Steve', self::IP));

        $run->dns_record_id = 'rec-1';
        $run->save();
        $this->assertSame('ATM9 is up! Your computer still has its old address: wait a minute and join again.', $this->replies()->join('atm9.example.com', 'Steve', self::IP));

        $run->status = RunStatus::StopFailed;
        $run->save();
        $this->assertSame('ATM9 is saving its world and stopping. Join again in a few minutes to start it.', $this->replies()->join('atm9.example.com', 'Steve', self::IP));
        $this->assertSame(1, ServerRun::query()->count());
    }

    /** Serves a picture the way a link import's file is served in tests. */
    private function iconLink(string $name, string $bytes): string
    {
        app(WorldStorage::class)->disk()->put(FakeLinkFetcher::FOLDER.'/'.$name, $bytes);

        return 'https://'.FakeLinkFetcher::HOST.'/'.$name;
    }

    private static function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public function test_the_icon_comes_from_the_cache_the_sweep_fills(): void
    {
        if (! Favicons::supported()) {
            $this->markTestSkipped('GD is not loaded (run with -d extension=gd).');
        }

        $server = $this->server();
        $server->update(['icon_url' => $this->iconLink('atm9.png', self::png(200, 100))]);

        $this->assertArrayNotHasKey('favicon', $this->replies()->status('atm9.example.com'));

        $this->artisan('servers:sweep')->assertSuccessful();

        $favicon = $this->replies()->status('atm9.example.com')['favicon'];
        $this->assertStringStartsWith('data:image/png;base64,', $favicon);
        $png = (string) base64_decode(substr($favicon, strlen('data:image/png;base64,')), true);
        $this->assertSame([64, 64], array_slice((array) getimagesizefromstring($png), 0, 2));

        // Cached: the next sweep doesn't fetch again; a new URL is fetched; no URL, no icon.
        $this->iconLink('atm9.png', 'changed');
        $this->artisan('servers:sweep')->assertSuccessful();
        $this->assertSame($favicon, $this->replies()->status('atm9.example.com')['favicon']);
        $server->update(['icon_url' => $this->iconLink('new.png', self::png(64, 64))]);
        $this->artisan('servers:sweep')->assertSuccessful();
        $this->assertNotSame($favicon, $this->replies()->status('atm9.example.com')['favicon']);
        $server->update(['icon_url' => null]);
        $this->artisan('servers:sweep')->assertSuccessful();
        $this->assertArrayNotHasKey('favicon', $this->replies()->status('atm9.example.com'));
    }

    public function test_an_icon_that_cant_be_fetched_or_read_is_left_out_and_tried_later(): void
    {
        $server = $this->server();

        foreach ([
            $this->iconLink('broken.png', 'not an image'),
            $this->iconLink('big.png', str_repeat('x', 2 * 1024 * 1024 + 1)),
            $this->iconLink('nolength-big.png', str_repeat('x', 2 * 1024 * 1024 + 1)),
            'https://'.FakeLinkFetcher::HOST.'/missing.png',
            'https://elsewhere.invalid/a.png',
        ] as $url) {
            $server->update(['icon_url' => $url]);
            app(Favicons::class)->warm($server);
            $this->assertNull(app(Favicons::class)->get($server), $url);
            $this->assertSame(['url' => $url, 'data' => null], Cache::get("mvm:waker:favicon:{$server->id}"));
        }

        $this->assertNull(Favicons::toFavicon('not an image'));
    }

    public function test_a_picture_with_huge_dimensions_is_refused_from_its_header(): void
    {
        if (! Favicons::supported()) {
            $this->markTestSkipped('GD is not loaded (run with -d extension=gd).');
        }

        // Only the header says 20000 × 20000: a real one would need over a gigabyte.
        $huge = substr_replace(self::png(10, 10), pack('NN', 20_000, 20_000), 16, 8);
        $this->assertSame([20_000, 20_000], array_slice((array) getimagesizefromstring($huge), 0, 2));

        $this->assertNull(Favicons::toFavicon($huge));
        $this->assertNull(Favicons::toFavicon(self::png(2049, 1)));
        $this->assertNotNull(Favicons::toFavicon(self::png(2048, 1)));
    }

    public function test_an_icon_is_noted_as_failed_before_it_is_fetched(): void
    {
        $server = $this->server();
        $url = 'https://images.example.com/a.png';
        $server->update(['icon_url' => $url]);
        $key = "mvm:waker:favicon:{$server->id}";

        $links = new class($key) implements LinkFetcher
        {
            public mixed $cached = null;

            public function __construct(private readonly string $key) {}

            public function open(string $url): LinkDownload
            {
                $this->cached = Cache::get($this->key);

                throw new \RuntimeException('Stopped here.');
            }
        };

        if (! Favicons::supported()) {
            $this->markTestSkipped('GD is not loaded (run with -d extension=gd).');
        }

        (new Favicons($links))->warm($server);
        $this->assertSame(['url' => $url, 'data' => null], $links->cached);
    }
}
