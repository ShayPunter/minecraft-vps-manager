<?php

namespace Tests\Feature\Servers;

use App\Enums\Visibility;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Servers\ServerCatalog;
use App\Servers\ServerLauncher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

/** Admin → Servers: what runs now and what it costs (#6744). FakeCloudProvider's prices. */
class RunningNowTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeWorldStorage();
        config(['minecraft.max_running' => 5]);
        $this->admin = User::factory()->admin()->create(['name' => 'Pat']);
    }

    /** @return array<string, mixed> */
    private function running(): array
    {
        $running = [];
        $this->actingAs($this->admin)->get('/admin/servers')->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$running): void {
                $running = json_decode((string) json_encode($page->toArray()['props']['running']), true);
            });

        return $running;
    }

    public function test_the_list_says_how_many_run_what_they_cost_and_who_started_them(): void
    {
        $this->assertSame(['count' => 0, 'hourly' => null, 'unpriced' => 0, 'runs' => []], $this->running());

        app(ServerCatalog::class)->types();
        $launcher = $this->app->make(ServerLauncher::class);
        $mine = Server::factory()->create();
        $public = Server::factory()->create(['visibility' => Visibility::Public, 'server_type' => 'cx43']);
        $joined = Server::factory()->create();
        $launcher->start($mine, $this->admin, null);
        $launcher->start($public, null, '203.0.113.9');
        $launcher->start($joined, null, '203.0.113.9', byJoin: true);

        $running = $this->running();
        $this->assertSame(3, $running['count']);
        $this->assertEqualsWithDelta(0.0104 + 0.0192 + 0.0104, $running['hourly'], 0.00001);
        $this->assertSame(0, $running['unpriced']);
        $this->assertSame(['Pat', 'a guest', 'joining'], [
            $running['runs'][$mine->id]['by'], $running['runs'][$public->id]['by'], $running['runs'][$joined->id]['by'],
        ]);
        $this->assertNotNull($running['runs'][$mine->id]['since']);

        // Another type picked while it runs is for the next start: the VPS costs what it did.
        $public->update(['server_type' => 'cx33']);
        $this->assertEqualsWithDelta(0.04, $this->running()['hourly'], 0.00001);

        // A run from before the type was kept.
        ServerRun::query()->where('server_id', $mine->id)->update(['server_type' => null]);
        $running = $this->running();
        $this->assertEqualsWithDelta(0.0296, $running['hourly'], 0.00001);
        $this->assertSame(1, $running['unpriced']);
    }

    public function test_an_expired_price_list_is_loaded_after_the_answer(): void
    {
        $this->app->make(ServerLauncher::class)->start(Server::factory()->create(), $this->admin, null);
        Cache::flush();

        // Not known yet, and not waited for; the next look has it.
        $this->assertSame([null, 1], [($first = $this->running())['hourly'], $first['unpriced']]);
        $this->assertEqualsWithDelta(0.0104, $this->running()['hourly'], 0.00001);

        // An expired list: its prices are still used.
        $this->travel(2)->hours();
        $this->assertEqualsWithDelta(0.0104, $this->running()['hourly'], 0.00001);
    }

    public function test_players_dont_get_it(): void
    {
        $player = User::factory()->create();
        $this->actingAs($player)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->missing('running'));
        $this->actingAs($player)->get('/admin/servers')->assertNotFound();
    }
}
