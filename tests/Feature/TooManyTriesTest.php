<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\TooManyTries;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Each kind of action has its own limit, and going over it says so (#6751).
 */
class TooManyTriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->admin()->create());
        Server::factory()->create(['slug' => 'vanilla']);
    }

    /** As the page's own buttons send it. */
    private function visit(string $method, string $url, array $data = []): TestResponse
    {
        return $this->from('/admin/alerts')->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $this->app->make(HandleInertiaRequests::class)->version(new Request),
        ])->{$method}($url, $data);
    }

    public function test_browsing_files_doesnt_use_up_the_other_buttons(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->getJson('/admin/servers/vanilla/files')->assertOk();
        }

        // Answered by the page itself: there's no webhook to test.
        $this->visit('post', '/admin/alerts/test')->assertSessionHasErrors('test');
        $this->visit('post', '/admin/world-storage/test')->assertSessionHasErrors('driver');
    }

    public function test_each_limit_works_by_itself_and_says_so(): void
    {
        for ($i = 0; $i < TooManyTries::PER_MINUTE['alert-test']; $i++) {
            $this->visit('post', '/admin/alerts/test')->assertSessionHasErrors('test');
        }

        $this->visit('post', '/admin/alerts/test')->assertRedirect('/admin/alerts')
            ->assertInertiaFlash('toast', ['type' => 'error', 'message' => 'Too many tries. Wait a minute.']);

        // Saving, DNS and the rest still answer.
        $this->visit('put', '/admin/alerts', ['webhook_url' => ''])->assertSessionHasErrors('webhook_url');
        $this->visit('put', '/admin/dns')->assertSessionHasErrors();

        // Another admin has their own.
        $this->actingAs(User::factory()->admin()->create());
        $this->visit('post', '/admin/alerts/test')->assertSessionHasErrors('test');
    }

    public function test_a_put_over_the_limit_is_followed_with_a_get(): void
    {
        for ($i = 0; $i < TooManyTries::PER_MINUTE['alert-save']; $i++) {
            $this->visit('put', '/admin/alerts', ['webhook_url' => '']);
        }

        $this->visit('put', '/admin/alerts', ['webhook_url' => ''])->assertStatus(303)
            ->assertInertiaFlash('toast.message', TooManyTries::MESSAGE);
    }

    public function test_the_file_manager_gets_it_as_its_own_error(): void
    {
        for ($i = 0; $i < TooManyTries::PER_MINUTE['server-files']; $i++) {
            $this->getJson('/admin/servers/vanilla/files');
        }

        $this->getJson('/admin/servers/vanilla/files')->assertOk()->assertExactJson(['error' => TooManyTries::MESSAGE]);
    }

    public function test_downloads_have_their_own_limits(): void
    {
        for ($i = 0; $i < TooManyTries::PER_MINUTE['file-download']; $i++) {
            $this->get('/admin/servers/vanilla/files/download?path=a.txt')->assertOk();
        }

        $this->get('/admin/servers/vanilla/files/download?path=a.txt')->assertOk()->assertExactJson(['error' => TooManyTries::MESSAGE]);
        // Browsing goes on, and the log is counted apart (404: this server never ran).
        $this->assertArrayHasKey('run', $this->getJson('/admin/servers/vanilla/files')->assertOk()->json());
        $this->get('/admin/servers/vanilla/log/download')->assertNotFound();
    }

    public function test_no_route_has_an_unnamed_limit(): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                $this->assertDoesNotMatchRegularExpression('/^throttle:\d/', is_string($middleware) ? $middleware : '', "{$route->uri()}: unnamed limits share one counter per user.");
            }
        }
    }
}
