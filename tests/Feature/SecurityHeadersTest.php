<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Models\Server;
use App\Models\User;
use App\Models\WorldStorageSetting;
use App\WorldStorage\S3Transfers;
use App\WorldStorage\WorldStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

/**
 * Every response carries the security headers (#5533), error pages and the routes outside
 * the web group included.
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFakeWorldStorage();
    }

    private function assertHeaders(TestResponse $response, string $referrer = 'strict-origin-when-cross-origin'): void
    {
        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        $response->assertHeaderMissing('Content-Security-Policy-Report-Only');
        $this->assertStringEndsWith(SecurityHeaders::CONTENT_SECURITY_POLICY, (string) $response->headers->get('Content-Security-Policy'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', $referrer);
        $response->assertHeader('Permissions-Policy', SecurityHeaders::PERMISSIONS_POLICY);
        $this->assertStringContainsString("frame-ancestors 'none'", (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_pages_errors_and_the_routes_outside_the_web_group_send_them(): void
    {
        $this->assertHeaders($this->get('/')->assertOk());
        $this->assertHeaders($this->get('/login')->assertOk());
        $this->assertHeaders($this->get('/no-such-page')->assertNotFound());
        $this->assertHeaders($this->get('/dashboard')->assertRedirect('/login'));
        $this->assertHeaders($this->get('/version')->assertOk());
        $this->assertHeaders($this->get('/up')->assertOk());
        $this->assertHeaders($this->call('POST', '/runs/999999/log', [], [], [], [], "x\n")->assertNotFound());
        $this->assertHeaders($this->post('/servers/no-such-server/start')->assertNotFound());
    }

    public function test_signed_in_pages_send_them(): void
    {
        $this->assertHeaders($this->actingAs(User::factory()->admin()->create())->get('/dashboard')->assertOk());
        $this->assertHeaders($this->get('/admin/servers')->assertOk());
    }

    public function test_scripts_need_the_pages_own_nonce(): void
    {
        $first = $this->get('/login')->assertOk();
        $second = $this->get('/login')->assertOk();

        $this->assertNotSame($this->nonceOf($first), $this->nonceOf($second));

        // Every script that runs carries it. The page's data is JSON, which a browser never runs.
        preg_match_all('/<script\b[^>]*>/', (string) $second->getContent(), $scripts);
        $running = array_filter($scripts[0], fn (string $tag): bool => ! str_contains($tag, 'application/json'));
        $this->assertNotEmpty($running);

        foreach ($running as $tag) {
            $this->assertStringContainsString('nonce="'.$this->nonceOf($second).'"', $tag);
        }
    }

    public function test_error_pages_have_the_policy_and_other_answers_do_not(): void
    {
        $this->nonceOf($this->get('/no-such-page')->assertNotFound());
        $this->get('/version')->assertOk()->assertHeader('Content-Security-Policy', SecurityHeaders::CONTENT_SECURITY_POLICY);
    }

    public function test_only_the_edit_page_may_send_to_the_bucket(): void
    {
        $server = Server::factory()->create();
        $edit = "/admin/servers/{$server->slug}/edit";
        $this->actingAs(User::factory()->admin()->create());

        $this->assertSame("connect-src 'self'", $this->connectSrc($this->get($edit)->assertOk()));

        $this->saveS3();

        $this->assertSame("connect-src 'self' https://".S3Transfers::FAKE_HOST, $this->connectSrc($this->get($edit)->assertOk()));
        $this->assertSame("connect-src 'self'", $this->connectSrc($this->get('/admin/servers')->assertOk()));
    }

    public function test_the_edit_page_opens_as_a_whole_page_with_s3_storage(): void
    {
        $server = Server::factory()->create();
        $edit = "/admin/servers/{$server->slug}/edit";
        $this->actingAs(User::factory()->admin()->create())->get('/admin/servers');
        $inertia = ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion()];

        $this->get($edit, [...$inertia, 'Referer' => url('/admin/servers')])->assertOk();

        $this->saveS3();

        $this->get($edit, [...$inertia, 'Referer' => url('/admin/servers')])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', url($edit));
        // A save that comes back to it, with text still open in the file manager.
        $this->get($edit, [...$inertia, 'Referer' => url($edit)])->assertOk();
    }

    private function saveS3(): void
    {
        $row = WorldStorageSetting::query()->sole();
        $row->forceFill(['driver' => 's3', 'host' => 's3.example.com', 'port' => 443, 'bucket' => 'worlds', 'host_key' => null, 'endpoint' => 'https://s3.example.com', 'region' => 'eu-central-1'])->save();
        $this->app->forgetInstance(WorldStorage::class);
    }

    private function nonceOf(TestResponse $response): string
    {
        $this->assertSame(1, preg_match("/script-src 'self' 'nonce-([A-Za-z0-9]{40})';/", (string) $response->headers->get('Content-Security-Policy'), $match));

        return $match[1];
    }

    private function connectSrc(TestResponse $response): string
    {
        preg_match('/connect-src [^;]+/', (string) $response->headers->get('Content-Security-Policy'), $match);

        return $match[0] ?? '';
    }

    public function test_the_share_page_keeps_its_own_referrer_policy(): void
    {
        $server = Server::factory()->linkOnly()->create();

        $response = $this->get('/s/'.$server->share_token)->assertOk();

        // no-referrer, so the token never leaves in a Referer.
        $this->assertHeaders($response, 'no-referrer');
        $response->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
