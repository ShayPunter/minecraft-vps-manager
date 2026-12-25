<?php

namespace Tests\Feature;

use App\Enums\Visibility;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** The app's own error page (#6745). */
class ErrorPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_error_has_the_apps_look_and_a_way_out(): void
    {
        config(['app.debug' => false]);
        Route::get('/_error/{status}', fn (int $status) => abort($status, 'Internal detail'));

        $titles = [
            403 => "You can't open this page",
            404 => "This page doesn't exist",
            405 => "That didn't work",
            419 => 'This page was open for too long',
            429 => 'Too many tries',
            500 => 'Something went wrong',
            502 => 'Something went wrong',
            503 => "We're updating the site",
        ];

        foreach ($titles as $status => $title) {
            $this->get("/_error/{$status}")
                ->assertStatus($status)
                ->assertSee($title)
                ->assertSee(config('app.name'))
                ->assertSee('See the servers')
                ->assertDontSee('Internal detail');
        }
    }

    public function test_every_404_is_the_same_page(): void
    {
        $private = Server::factory()->create(['slug' => 'secret']);
        $shared = Server::factory()->linkOnly()->create();
        $dead = '/s/'.$shared->share_token;
        $shared->update(['visibility' => Visibility::Private]);

        $unknown = $this->get('/no-such-page')->assertNotFound()->getContent();
        $this->assertIsString($unknown);
        $this->assertStringContainsString(
            'If someone sent you a link to a server, it may have been replaced: ask them for a new one.',
            $unknown,
        );

        $this->assertSame($unknown, $this->get($dead)->assertNotFound()->getContent());
        $this->assertSame($unknown, $this->get('/s/'.str_repeat('a', 40))->assertNotFound()->getContent());
        $this->assertSame($unknown, $this->post("/servers/{$private->slug}/start")->assertNotFound()->getContent());
        $this->assertSame($unknown, $this->post('/servers/no-such-server/start')->assertNotFound()->getContent());

        // A player can't tell that there are admin pages.
        $this->actingAs(User::factory()->create());
        $this->assertSame($unknown, $this->get('/admin/users')->assertNotFound()->getContent());
        $this->assertSame($unknown, $this->get('/admin/no-such-page')->assertNotFound()->getContent());
    }

    public function test_it_follows_the_appearance_setting(): void
    {
        $dark = 'color-scheme: dark';
        $media = 'prefers-color-scheme: dark';

        $this->get('/nope')->assertSee('color-scheme: light')->assertSee($media);
        $this->withUnencryptedCookie('appearance', 'light')->get('/nope')->assertDontSee($dark)->assertDontSee($media);
        $this->withUnencryptedCookie('appearance', 'dark')->get('/nope')->assertSee($dark)->assertDontSee($media);
        $this->withUnencryptedCookie('appearance', '"><script>')->get('/nope')->assertDontSee('"><script>', false);
    }

    public function test_500_and_503_need_no_database(): void
    {
        $database = config('database.default');
        config([
            'app.debug' => false,
            'session.driver' => 'database',
            'cache.default' => 'database',
            'database.connections.broken' => ['driver' => 'sqlite', 'database' => '/no/such/folder/database.sqlite'],
            'database.default' => 'broken',
        ]);
        DB::purge('broken');
        Route::get('/_updating', fn () => abort(503));

        try {
            $this->get('/')->assertInternalServerError()->assertSee('Something went wrong')->assertSee('See the servers');
            $this->get('/_updating')->assertServiceUnavailable()->assertSee('See the servers');
        } finally {
            config(['database.default' => $database]);
        }
    }

    public function test_api_callers_still_get_json(): void
    {
        $this->getJson('/no-such-page')->assertNotFound()->assertHeader('Content-Type', 'application/json');
    }
}
