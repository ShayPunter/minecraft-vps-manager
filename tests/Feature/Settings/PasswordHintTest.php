<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Support\PasswordHint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The password rules, shown before anyone has to guess them (#6759). */
class PasswordHintTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCTION = 'At least 12 characters, with upper and lower case letters, a number and a symbol. Passwords known from a leak are refused.';

    public function test_the_hint_follows_the_rule(): void
    {
        $this->assertSame('At least 8 characters.', PasswordHint::text());
        $this->assertSame('At least 10 characters, with a letter.', PasswordHint::text(Password::min(10)->letters()));
        $this->assertSame(
            'At least 9 characters, with a number and a symbol.',
            PasswordHint::text(Password::min(9)->numbers()->symbols()),
        );

        $this->app->detectEnvironment(fn (): string => 'production');
        $this->assertSame(self::PRODUCTION, PasswordHint::text());
    }

    public function test_every_form_with_a_new_password_shows_it(): void
    {
        $admin = User::factory()->admin()->create();

        $this->get('/reset-password/some-token?email=a@example.com')
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/ResetPassword')
                ->where('passwordHint', PasswordHint::text()));

        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        foreach (['/settings/security', '/admin/users/create', "/admin/users/{$admin->id}/edit"] as $url) {
            $this->get($url)->assertInertia(fn (Assert $page) => $page->where('passwordHint', PasswordHint::text()));
        }
    }

    public function test_a_refused_password_names_every_broken_rule(): void
    {
        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers()->symbols());
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->from('/admin/users/create')
            ->followingRedirects()
            ->post('/admin/users', [
                'name' => '',
                'email' => 'new@example.com',
                'role' => 'player',
                'password' => 'sunflower',
                'password_confirmation' => 'sunflowers',
            ])
            ->assertInertia(fn (Assert $page) => $page
                ->where('errors.name', 'The name field is required.')
                ->where('errors.password', fn (string $message): bool => str_contains($message, 'at least 12 characters')
                    && str_contains($message, 'one uppercase and one lowercase letter')
                    && str_contains($message, 'at least one number')
                    && str_contains($message, 'at least one symbol')
                    && str_contains($message, 'confirmation does not match')));
    }
}
