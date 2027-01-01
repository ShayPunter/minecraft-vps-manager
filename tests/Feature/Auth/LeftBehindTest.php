<?php

namespace Tests\Feature\Auth;

use App\Models\PasswordLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 7184: what stays in the session after a refused form, and in the browser after logging out.
 */
class LeftBehindTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string, array<string, string>}>
     */
    public static function forms(): array
    {
        return [
            'DNS' => ['put', '/admin/dns', ['api_token' => 'made-up-token']],
            'world storage' => ['put', '/admin/world-storage', ['private_key' => 'made-up-key', 'password' => 'made-up-password']],
            'alerts' => ['put', '/admin/alerts', ['webhook_url' => 'http://made-up.example.com/hook']],
        ];
    }

    /**
     * @param  array<string, string>  $secrets
     */
    #[DataProvider('forms')]
    public function test_a_refused_form_leaves_no_secret_in_the_session(string $method, string $url, array $secrets): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->{$method}($url, ['marker' => 'kept', ...$secrets])
            ->assertSessionHasErrors();

        $this->assertSame('kept', session()->getOldInput('marker'));
        foreach ($secrets as $field => $secret) {
            $this->assertNull(session()->getOldInput($field));
            $this->assertStringNotContainsString($secret, (string) json_encode(session()->all()));
        }
    }

    public function test_pages_are_encrypted_in_the_browsers_history(): void
    {
        $page = $this->pageOf($this->actingAs(User::factory()->create())->get('/dashboard')->assertOk());

        $this->assertTrue($page['encryptHistory']);
        $this->assertArrayNotHasKey('clearHistory', $page);
    }

    public function test_logging_out_clears_the_history_once(): void
    {
        $this->actingAs(User::factory()->create())->post('/logout')->assertRedirect('/');

        $this->assertTrue($this->pageOf($this->get('/'))['clearHistory']);
        $this->assertArrayNotHasKey('clearHistory', $this->pageOf($this->get('/')));
    }

    public function test_deleting_the_account_clears_the_history(): void
    {
        $this->actingAs(User::factory()->create())
            ->delete('/settings/profile', ['password' => 'password'])
            ->assertRedirect('/');

        $this->assertTrue($this->pageOf($this->get('/'))['clearHistory']);
    }

    public function test_a_password_link_clears_the_history_of_whoever_was_logged_in(): void
    {
        $url = PasswordLink::issue(User::factory()->create());

        $this->actingAs(User::factory()->admin()->create())
            ->post($url, ['password' => 'a-new-password', 'password_confirmation' => 'a-new-password'])
            ->assertRedirect('/dashboard');

        $this->assertTrue($this->pageOf($this->get('/dashboard'))['clearHistory']);
    }

    /**
     * @return array<string, mixed>
     */
    private function pageOf(TestResponse $response): array
    {
        return $response->viewData('page');
    }
}
