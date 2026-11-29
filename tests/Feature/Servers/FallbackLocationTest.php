<?php

namespace Tests\Feature\Servers;

use App\Cloud\CloudException;
use App\Cloud\CloudProvider;
use App\Cloud\CloudServer;
use App\Cloud\FakeCloudProvider;
use App\Cloud\ServerSpec;
use App\Enums\RunStatus;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Servers\ServerLauncher;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

/**
 * Fallback locations (Shay, Nov 29): "if hetzner does not have an instance available in
 * nuremberg I could provision one in falkenstein instead". A start tries the server's own
 * location, then each fallback in order, only while Hetzner says it has no room.
 */
class FallbackLocationTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeWorldStorage();
        Notification::fake();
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

    /**
     * @return array<string, mixed>
     */
    private function valid(array $overrides = []): array
    {
        return [
            'name' => 'Nuremberg',
            'slug' => 'nuremberg',
            'visibility' => 'private',
            'server_type' => 'cx33',
            'location' => 'nbg1',
            'software' => 'custom',
            'start_command' => './run.sh',
            'java_version' => '21',
            'idle_minutes' => '15',
            ...$overrides,
        ];
    }

    public function test_a_full_location_falls_back_to_the_next_one_in_order(): void
    {
        $server = Server::factory()->create(['slug' => 'atm', 'location' => 'nbg1', 'fallback_locations' => ['fsn1', 'hel1']]);
        $this->cloud()->fullIn(['nbg1']);

        $run = $this->start($server);

        $this->assertSame(RunStatus::Booting, $run->status);
        $this->assertSame('fsn1', $run->location);
        $this->assertSame('fsn1', $this->cloud()->rawServer((int) $run->provider_server_id)['location'] ?? null);
        $this->assertCount(1, $this->cloud()->managedServers());

        // Admins see where it went; players don't.
        $this->actingAs(User::factory()->admin()->create())->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('servers.0.location_note', 'Running in fsn1: nbg1 had no room for cx33.'));
        $this->actingAs(User::factory()->create())->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('servers.0.location_note', null));
    }

    public function test_the_own_location_is_used_when_it_has_room(): void
    {
        $run = $this->start(Server::factory()->create(['slug' => 'atm', 'location' => 'nbg1', 'fallback_locations' => ['fsn1']]));

        $this->assertSame('nbg1', $run->location);
        $this->actingAs(User::factory()->admin()->create())->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('servers.0.location_note', null));
    }

    public function test_every_location_full_fails_the_start_naming_them(): void
    {
        $server = Server::factory()->create(['slug' => 'atm', 'location' => 'nbg1', 'fallback_locations' => ['fsn1', 'hel1']]);
        $this->cloud()->fullIn(['nbg1', 'fsn1', 'hel1']);

        $run = $this->start($server);

        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertSame('No location had room for cx33 (nbg1, fsn1, hel1). Try again later. Last answer: error during placement.', $run->error);
        $this->assertSame([], $this->cloud()->managedServers());
        // The run's SSH key went with it.
        $this->assertSame([], $this->cloud()->managedSshKeys());
    }

    public function test_without_fallbacks_a_full_location_says_how_to_add_one(): void
    {
        $this->cloud()->fullIn(['nbg1']);

        $run = $this->start(Server::factory()->create(['slug' => 'atm', 'location' => 'nbg1']));

        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertSame('The cloud provider has no room for cx33 in nbg1 right now (error during placement). Try again later, or add a fallback location under Machine.', $run->error);
    }

    public function test_other_refusals_dont_try_the_fallbacks(): void
    {
        $tried = new \ArrayObject;
        $this->app->instance(CloudProvider::class, new class($this->app->make(Repository::class), $tried) extends FakeCloudProvider
        {
            /** @param \ArrayObject<int, string> $tried */
            public function __construct(Repository $cache, private readonly \ArrayObject $tried)
            {
                parent::__construct($cache);
            }

            public function createServer(ServerSpec $spec): CloudServer
            {
                $this->tried->append($spec->location);

                throw new CloudException('resource_limit_exceeded', 'server limit reached for this project');
            }
        });

        $run = $this->start(Server::factory()->create(['slug' => 'atm', 'location' => 'nbg1', 'fallback_locations' => ['fsn1']]));

        $this->assertSame(RunStatus::Failed, $run->status);
        $this->assertSame(['nbg1'], $tried->getArrayCopy());
        $this->assertSame('The cloud provider refused to create the VPS: server limit reached for this project', $run->error);
    }

    public function test_a_placement_error_falls_back_too(): void
    {
        $this->app->instance(CloudProvider::class, new class($this->app->make(Repository::class)) extends FakeCloudProvider
        {
            public function createServer(ServerSpec $spec): CloudServer
            {
                if ($spec->location === 'nbg1') {
                    throw new CloudException('placement_error', 'An error during the placement occurred', 412);
                }

                return parent::createServer($spec);
            }
        });

        $run = $this->start(Server::factory()->create(['slug' => 'atm', 'location' => 'nbg1', 'fallback_locations' => ['fsn1']]));

        $this->assertSame('fsn1', $run->location);
    }

    public function test_a_fallback_that_doesnt_sell_the_type_is_skipped(): void
    {
        // CCX23 isn't sold in Helsinki (FakeCloudProvider), so the start goes on to fsn1.
        $server = Server::factory()->create(['slug' => 'ded', 'server_type' => 'ccx23', 'location' => 'nbg1', 'fallback_locations' => ['hel1', 'fsn1']]);
        $this->cloud()->fullIn(['nbg1']);

        $this->assertSame('fsn1', $this->start($server)->location);
    }

    public function test_the_form_saves_fallbacks_in_order_and_drops_its_own_location(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/admin/servers', $this->valid(['fallback_locations' => ['hel1', 'nbg1', 'fsn1', 'hel1']]))
            ->assertSessionHasNoErrors();
        $server = Server::query()->sole();
        $this->assertSame(['hel1', 'fsn1'], $server->fallback_locations);
        $this->assertSame(['nbg1', 'hel1', 'fsn1'], $server->locationsToTry());

        $this->actingAs($admin)->get('/admin/servers/nuremberg/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('server.fallback_locations', ['hel1', 'fsn1']));

        // Nothing ticked: the field isn't sent at all, and the list is cleared.
        $this->actingAs($admin)->put('/admin/servers/nuremberg', $this->valid())->assertSessionHasNoErrors();
        $this->assertNull($server->refresh()->fallback_locations);
    }

    public function test_the_form_refuses_unknown_locations_and_ones_that_dont_sell_the_type(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/admin/servers', $this->valid(['fallback_locations' => ['mars1']]))
            ->assertSessionHasErrors(['fallback_locations' => 'Pick fallback locations from the list.']);
        $this->actingAs($admin)->post('/admin/servers', $this->valid(['fallback_locations' => ['a b']]))
            ->assertSessionHasErrors('fallback_locations.0');
        $this->actingAs($admin)->post('/admin/servers', $this->valid(['server_type' => 'ccx23', 'fallback_locations' => ['hel1']]))
            ->assertSessionHasErrors(['fallback_locations' => "CCX23 Dedicated isn't sold in hel1: untick it or pick another type."]);
        $this->assertSame(0, Server::query()->count());
    }
}
