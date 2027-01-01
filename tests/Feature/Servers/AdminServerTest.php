<?php

namespace Tests\Feature\Servers;

use App\Cloud\CloudProvider;
use App\Cloud\FakeCloudProvider;
use App\Enums\RunStatus;
use App\Enums\Visibility;
use App\Models\Server;
use App\Models\User;
use App\Models\WorldStorageSetting;
use App\Servers\ServerCatalog;
use App\Servers\ServerLauncher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

class AdminServerTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeWorldStorage();
    }

    /**
     * @return array<string, mixed>
     */
    private function valid(array $overrides = []): array
    {
        return [
            'name' => 'All The Mods 9',
            'slug' => 'atm9',
            'description' => 'Modpack, 1.20.1',
            'visibility' => 'public',
            'icon_url' => '',
            'server_type' => 'cx33',
            'location' => 'fsn1',
            'start_command' => './run.sh',
            'java_version' => '17',
            'idle_minutes' => '15',
            ...$overrides,
        ];
    }

    public function test_extra_ports_are_checked_and_kept(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);

        $this->actingAs($admin)->put('/admin/servers/atm9', $this->valid(['extra_ports' => '24454/udp, 8123']))->assertRedirect('/admin/servers');
        $this->assertSame('24454/udp, 8123', $server->refresh()->extra_ports);
        $this->actingAs($admin)->get('/admin/servers/atm9/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('server.extra_ports', '24454/udp, 8123'));

        foreach (['22', '22/tcp', '70000', '0', '80/icmp', '8123; reboot', "8123'", '1,2,3,4,5,6,7,8,9,10,11'] as $bad) {
            $this->actingAs($admin)->put('/admin/servers/atm9', $this->valid(['extra_ports' => $bad]))
                ->assertSessionHasErrors('extra_ports');
        }

        $this->actingAs($admin)->put('/admin/servers/atm9', $this->valid(['extra_ports' => '']))->assertRedirect('/admin/servers');
        $this->assertNull($server->refresh()->extra_ports);
    }

    public function test_players_cant_see_the_servers_admin(): void
    {
        $player = User::factory()->create();
        $server = Server::factory()->create();

        $this->actingAs($player)->get('/admin/servers')->assertNotFound();
        $this->actingAs($player)->get('/admin/servers/create')->assertNotFound();
        $this->actingAs($player)->post('/admin/servers', $this->valid())->assertNotFound();
        $this->actingAs($player)->post("/admin/servers/{$server->slug}/stop")->assertNotFound();
        $this->assertSame(1, Server::query()->count());
    }

    public function test_the_form_offers_the_providers_types_with_the_default_selected(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/admin/servers/create')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('admin/servers/Create')
                ->where('catalog.defaults', ['server_type' => 'cx33', 'location' => 'fsn1'])
                // cpx21 is retired everywhere, so it isn't offered (#5321).
                ->has('catalog.types', 5)
                ->where('catalog.types.1', [
                    'name' => 'cx33',
                    'label' => 'CX33 · 4 vCPU · 8 GB RAM · 80 GB disk',
                    'group' => 'Shared vCPU',
                    'prices' => [
                        'fsn1' => ['hourly' => '€0.0104/hour', 'monthly' => '€6.49/month', 'sort' => 6.49],
                        'nbg1' => ['hourly' => '€0.0104/hour', 'monthly' => '€6.49/month', 'sort' => 6.49],
                        'hel1' => ['hourly' => '€0.0104/hour', 'monthly' => '€6.49/month', 'sort' => 6.49],
                    ],
                ])
                ->where('catalog.types.2.label', 'CAX31 · 8 vCPU (Arm) · 16 GB RAM · 160 GB disk')
                ->where('catalog.types.3.group', 'Dedicated vCPU')
                // cx53 is retired in Germany: only Helsinki's price is sent.
                ->where('catalog.types.4.name', 'cx53')
                ->where('catalog.types.4.prices', fn ($prices): bool => array_keys(collect($prices)->all()) === ['hel1'])
                ->has('catalog.locations', 3)
                ->where('catalog.error', null)
                ->where('javaVersions', [17, 21, 25]));
    }

    public function test_the_default_is_the_cheapest_type_with_8_gb_in_germany(): void
    {
        $this->assertSame(
            ['server_type' => 'cx33', 'location' => 'fsn1'],
            $this->app->make(ServerCatalog::class)->defaults(),
        );
    }

    public function test_the_list_and_the_new_server_page_say_when_world_storage_is_missing(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/admin/servers')->assertInertia(fn (AssertableInertia $page) => $page->where('storageProblem', null));
        $this->actingAs($admin)->get('/admin/servers/create')->assertInertia(fn (AssertableInertia $page) => $page->where('storageProblem', null));

        WorldStorageSetting::query()->delete();
        config(['world_storage.env' => []]);
        $problem = "World storage isn't set up yet: fill it in under Admin → World storage.";
        $this->actingAs($admin)->get('/admin/servers')->assertInertia(fn (AssertableInertia $page) => $page->where('storageProblem', $problem));
        $this->actingAs($admin)->get('/admin/servers/create')->assertInertia(fn (AssertableInertia $page) => $page->where('storageProblem', $problem));
    }

    public function test_an_admin_creates_a_server(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/admin/servers', $this->valid())
            ->assertRedirect('/admin/servers');

        $server = Server::query()->sole();
        $this->assertSame('atm9', $server->slug);
        $this->assertSame(Visibility::Public, $server->visibility);
        $this->assertNull($server->icon_url);
        $this->assertSame(17, $server->java_version);
        // Nothing exists at the provider until someone presses Start.
        $this->assertSame([], $this->app->make(CloudProvider::class)->managedServers());
    }

    public function test_the_slug_must_be_safe_and_unique(): void
    {
        $admin = User::factory()->admin()->create();
        Server::factory()->create(['slug' => 'taken']);

        foreach (['Has Spaces', 'semi;colon', 'a$(reboot)', '-leading', 'double--dash', 'taken'] as $slug) {
            $this->actingAs($admin)->post('/admin/servers', $this->valid(['slug' => $slug]))
                ->assertSessionHasErrors('slug');
        }

        // Upper case is lowered rather than refused.
        $this->actingAs($admin)->post('/admin/servers', $this->valid(['slug' => 'ATM9']))->assertSessionHasNoErrors();
        $this->assertTrue(Server::query()->where('slug', 'atm9')->exists());
    }

    public function test_the_type_must_be_sold_in_the_location(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/admin/servers', $this->valid(['server_type' => 'ccx23', 'location' => 'hel1']))
            ->assertSessionHasErrors(['server_type' => "CCX23 Dedicated isn't available in hel1."]);
        $this->actingAs($admin)->post('/admin/servers', $this->valid(['server_type' => 'cx999']))
            ->assertSessionHasErrors('server_type');
        $this->actingAs($admin)->post('/admin/servers', $this->valid(['location' => 'mars1']))
            ->assertSessionHasErrors('location');
        $this->actingAs($admin)->post('/admin/servers', $this->valid(['java_version' => '8']))
            ->assertSessionHasErrors('java_version');
        $this->actingAs($admin)->post('/admin/servers', $this->valid(['icon_url' => 'http://example.com/a.png']))
            ->assertSessionHasErrors('icon_url');

        $this->assertSame(0, Server::query()->count());
    }

    public function test_a_retired_type_is_refused_where_it_is_retired(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/admin/servers', $this->valid(['server_type' => 'cpx21', 'location' => 'fsn1']))
            ->assertSessionHasErrors(['server_type' => 'CPX21 is no longer offered in fsn1. Pick another type.']);
        $this->actingAs($admin)->post('/admin/servers', $this->valid(['server_type' => 'cx53', 'location' => 'nbg1']))
            ->assertSessionHasErrors(['server_type' => 'CX53 is no longer offered in nbg1. Pick another type.']);
        $this->assertSame(0, Server::query()->count());

        $this->actingAs($admin)->post('/admin/servers', $this->valid(['server_type' => 'cx53', 'location' => 'hel1']))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Server::query()->count());
    }

    public function test_a_server_keeps_its_retired_type_until_it_is_edited(): void
    {
        $admin = User::factory()->admin()->create();
        Server::factory()->create(['slug' => 'old', 'server_type' => 'cpx21', 'location' => 'fsn1']);

        $this->actingAs($admin)->get('/admin/servers/old/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('server.server_type', 'cpx21'));

        $this->actingAs($admin)->put('/admin/servers/old', $this->valid(['slug' => 'old', 'server_type' => 'cpx21']))
            ->assertSessionHasErrors(['server_type' => 'CPX21 is no longer offered in fsn1. Pick another type.']);
        $this->actingAs($admin)->put('/admin/servers/old', $this->valid(['slug' => 'old', 'server_type' => 'cx33']))
            ->assertSessionHasNoErrors();
    }

    public function test_the_start_command_must_be_one_line(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/admin/servers', $this->valid(['start_command' => "./run.sh\nrm -rf /"]))
            ->assertSessionHasErrors(['start_command' => 'Keep the start command on one line.']);
    }

    public function test_an_admin_edits_a_server(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'vanilla']);

        $this->actingAs($admin)->get('/admin/servers/vanilla/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('server.slug', 'vanilla'));

        $this->actingAs($admin)->put('/admin/servers/vanilla', $this->valid(['slug' => 'vanilla', 'name' => 'Vanilla 1.21']))
            ->assertRedirect('/admin/servers');

        $this->assertSame('Vanilla 1.21', $server->refresh()->name);
    }

    public function test_saving_says_what_applies_now_and_what_waits(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create([...$this->valid(['slug' => 'vanilla', 'name' => 'Vanilla']), 'icon_url' => null, 'software' => 'custom']);

        // Stopped: nothing waits, so nothing is said about it.
        $this->actingAs($admin)->put('/admin/servers/vanilla', $this->valid(['slug' => 'vanilla', 'name' => 'Vanilla', 'idle_minutes' => '30', 'server_type' => 'cx43']))
            ->assertInertiaFlash('toast.message', 'Saved Vanilla.');

        $this->app->make(ServerLauncher::class)->start($server->refresh(), $admin, null);

        // Running (#6750): the watchdog reads the idle time live, the VPS stays what it is.
        $this->actingAs($admin)->put('/admin/servers/vanilla', $this->valid(['slug' => 'vanilla', 'name' => 'Vanilla', 'idle_minutes' => '45', 'visibility' => 'private', 'whitelist_players' => 'Steve']))
            ->assertInertiaFlash('toast.message', 'Saved Vanilla. Applied now: visibility, idle time. From the next start: server type, whitelist.');

        // Nothing changed.
        $this->actingAs($admin)->put('/admin/servers/vanilla', $this->valid(['slug' => 'vanilla', 'name' => 'Vanilla', 'idle_minutes' => '45', 'visibility' => 'private', 'whitelist_players' => 'Steve']))
            ->assertInertiaFlash('toast.message', 'Saved Vanilla.');
    }

    public function test_a_save_stays_on_the_page_while_a_file_is_open(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);

        // Text in the file manager isn't saved (#6736): back to the same page, under the new slug.
        $this->actingAs($admin)->put("/admin/servers/{$server->slug}", $this->valid(['slug' => 'atm10', 'stay' => 1]))
            ->assertSessionHasNoErrors()->assertRedirect('/admin/servers/atm10/edit');
        $this->put('/admin/servers/atm10', $this->valid(['slug' => 'atm10']))->assertSessionHasNoErrors()->assertRedirect('/admin/servers');
    }

    public function test_a_running_servers_slug_cant_change_but_the_rest_can(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['name' => 'Vanilla', 'slug' => 'vanilla']);
        $launcher = $this->app->make(ServerLauncher::class);
        $run = $launcher->start($server, $admin, null)->refresh();

        $this->actingAs($admin)->put('/admin/servers/vanilla', $this->valid(['slug' => 'renamed']))
            ->assertSessionHasErrors(['slug' => "Stop Vanilla first: its slug can't change while it's running."]);
        $this->assertSame('vanilla', $server->refresh()->slug);

        // A stop that failed still has its world on the VPS under the old name.
        $run->status = RunStatus::StopFailed;
        $run->save();
        $this->actingAs($admin)->put('/admin/servers/vanilla', $this->valid(['slug' => 'renamed']))->assertSessionHasErrors('slug');

        $this->actingAs($admin)->put('/admin/servers/vanilla', $this->valid(['slug' => 'vanilla', 'name' => 'New name']))
            ->assertSessionHasNoErrors()->assertRedirect('/admin/servers');
        $this->assertSame('New name', $server->refresh()->name);

        $launcher->requestStop($run, 'admin');
        $this->assertSame(RunStatus::Stopped, $run->refresh()->status);
        $this->actingAs($admin)->put('/admin/servers/vanilla', $this->valid(['slug' => 'renamed']))->assertRedirect('/admin/servers');
        $this->assertSame('renamed', $server->refresh()->slug);
    }

    public function test_the_boot_timeout_is_optional_and_kept_within_limits(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);

        $this->actingAs($admin)->get('/admin/servers/atm9/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('server.boot_timeout_minutes', null)
                ->where('bootTimeouts', ['default' => 20, 'pack_install' => 60, 'per_gb' => 2, 'max' => 180, 'server_default' => 20]));
        $this->actingAs($admin)->get('/admin/servers/create')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('bootTimeouts.pack_install', 60)->where('bootTimeouts.server_default', null));

        $this->actingAs($admin)->put('/admin/servers/atm9', $this->valid(['boot_timeout_minutes' => '75']))->assertRedirect('/admin/servers');
        $this->assertSame(75, $server->refresh()->boot_timeout_minutes);

        foreach (['9', '181', 'soon'] as $bad) {
            $this->actingAs($admin)->put('/admin/servers/atm9', $this->valid(['boot_timeout_minutes' => $bad]))
                ->assertSessionHasErrors('boot_timeout_minutes');
        }
        $this->assertSame(75, $server->refresh()->boot_timeout_minutes);

        // Emptying the field goes back to the defaults.
        $this->actingAs($admin)->put('/admin/servers/atm9', $this->valid(['boot_timeout_minutes' => '']))->assertRedirect('/admin/servers');
        $this->assertNull($server->refresh()->boot_timeout_minutes);
        $this->assertSame(20, $server->bootTimeoutMinutes());
    }

    public function test_the_maximum_uptime_is_optional_and_kept_within_limits(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['slug' => 'atm9']);

        $this->actingAs($admin)->put('/admin/servers/atm9', $this->valid(['max_uptime_hours' => '12']))->assertRedirect('/admin/servers');
        $this->assertSame(12, $server->refresh()->max_uptime_hours);
        $this->actingAs($admin)->get('/admin/servers/atm9/edit')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('server.max_uptime_hours', 12));

        foreach (['0', '721', '1.5', 'soon'] as $bad) {
            $this->actingAs($admin)->put('/admin/servers/atm9', $this->valid(['max_uptime_hours' => $bad]))
                ->assertSessionHasErrors('max_uptime_hours');
        }

        $this->actingAs($admin)->put('/admin/servers/atm9', $this->valid(['max_uptime_hours' => '']))->assertRedirect('/admin/servers');
        $this->assertNull($server->refresh()->max_uptime_hours);
    }

    public function test_a_running_server_cant_be_deleted_until_stopped(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['name' => 'Vanilla', 'slug' => 'vanilla']);
        $run = $this->app->make(ServerLauncher::class)->start($server, $admin, null)->refresh();

        $this->actingAs($admin)->delete('/admin/servers/vanilla')
            ->assertInertiaFlash('toast.message', 'Stop Vanilla before deleting it.');
        $this->assertTrue(Server::query()->whereKey($server->id)->exists());

        $this->actingAs($admin)->post('/admin/servers/vanilla/stop')
            ->assertInertiaFlash('toast.type', 'success');

        $run->refresh();
        $this->assertSame(RunStatus::Stopped, $run->status);
        $this->assertNull($run->active_server_id);
        $this->assertNotNull($run->ended_at);
        /** @var FakeCloudProvider $cloud */
        $cloud = $this->app->make(CloudProvider::class);
        $this->assertNull($cloud->findServer((int) $run->provider_server_id));

        $this->actingAs($admin)->delete('/admin/servers/vanilla')->assertRedirect('/admin/servers');
        $this->assertFalse(Server::query()->whereKey($server->id)->exists());
    }
}
