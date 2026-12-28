<?php

namespace Tests\Feature\Auth;

use App\Http\ClientIp;
use App\Http\TooManyTries;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 7182: the signed-out pages never tell who has an account, and everything that checks a
 * password or sends a mail has a limit.
 */
class AccountLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const SENT = 'We have emailed your password reset link.';

    private function fromIp(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    public function test_forgot_password_answers_the_same_with_and_without_an_account(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'someone@example.com']);

        // Known, unknown, and known again within the minute (the broker's own limit).
        foreach (['someone@example.com', 'nobody@example.com', 'someone@example.com'] as $email) {
            $this->from('/forgot-password')->post(route('password.email'), ['email' => $email])
                ->assertRedirect('/forgot-password')->assertSessionHasNoErrors()->assertSessionHas('status', self::SENT);
            $this->postJson(route('password.email'), ['email' => $email])->assertOk()->assertExactJson(['message' => self::SENT]);
        }

        Notification::assertSentToTimes($user, ResetPassword::class, 1);
        Notification::assertCount(1);
    }

    public function test_a_made_up_reset_link_answers_the_same_too(): void
    {
        User::factory()->create(['email' => 'someone@example.com']);

        foreach (['someone@example.com', 'nobody@example.com'] as $email) {
            $this->post(route('password.update'), ['token' => 'made-up', 'email' => $email, 'password' => 'Long-enough-1234', 'password_confirmation' => 'Long-enough-1234'])
                ->assertSessionHasErrors(['email' => 'This password reset token is invalid.']);
        }
    }

    public function test_reset_mails_are_limited_per_address_typed_with_or_without_an_account(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'someone@example.com']);

        foreach (['someone@example.com', 'nobody@example.com'] as $email) {
            for ($i = 1; $i <= 6; $i++) {
                $this->fromIp("203.0.113.{$i}")->post(route('password.email'), ['email' => $email])->assertSessionHasNoErrors();
            }

            $this->fromIp('203.0.113.7')->from('/forgot-password')->post(route('password.email'), ['email' => strtoupper($email)])
                ->assertStatus(303)->assertRedirect('/forgot-password')->assertSessionHasErrors(['email' => TooManyTries::HOUR_MESSAGE]);
            $this->flushSession();
        }
    }

    #[DataProvider('resetForms')]
    public function test_the_reset_forms_are_limited_per_visitor(string $route): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->post(route($route), ['email' => "nobody{$i}@example.com", 'token' => 'x', 'password' => 'Long-enough-1234', 'password_confirmation' => 'Long-enough-1234']);
        }

        $this->flushSession();
        $this->post(route($route), ['email' => 'nobody11@example.com'])->assertSessionHasErrors(['email' => TooManyTries::MESSAGE]);
        $this->flushSession();
        $this->fromIp('203.0.113.9')->post(route('password.email'), ['email' => 'nobody12@example.com'])->assertSessionHasNoErrors();
    }

    /** @return array<string, array{string}> */
    public static function resetForms(): array
    {
        return ['asking for a link' => ['password.email'], 'the new password' => ['password.update']];
    }

    public function test_wrong_passwords_for_one_account_are_counted_from_everywhere_together(): void
    {
        User::factory()->create(['email' => 'owner@example.com']);
        $try = fn (int $i, string $password) => $this->fromIp("198.51.100.{$i}")->from('/login')
            ->post(route('login.store'), ['email' => 'owner@example.com', 'password' => $password]);

        // The owner's own sign-ins don't use it up.
        for ($i = 1; $i <= 3; $i++) {
            $try(200, 'password')->assertRedirect(route('dashboard'));
            $this->post(route('logout'));
        }

        for ($i = 1; $i <= TooManyTries::LOGIN_PER_HOUR; $i++) {
            $try($i, 'wrong')->assertSessionHasErrors(['email' => 'These credentials do not match our records.']);
        }

        $try(100, 'password')->assertRedirect('/login')->assertSessionHasErrors(['email' => TooManyTries::ACCOUNT_MESSAGE]);
        $this->assertGuest();

        // Other accounts still work, and so does this one an hour later.
        $this->flushSession();
        $this->fromIp('198.51.100.101')->post(route('login.store'), ['email' => 'other@example.com', 'password' => 'x'])
            ->assertSessionHasErrors(['email' => 'These credentials do not match our records.']);
        $this->travel(61)->minutes();
        $try(102, 'password')->assertRedirect(route('dashboard'));
        $this->assertAuthenticated();
    }

    public function test_addresses_of_one_ipv6_network_count_as_one(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->fromIp("2001:db8:1:2::{$i}")->post(route('login.store'), ['email' => 'a@example.com', 'password' => 'x'])->assertRedirect();
        }

        $this->fromIp('2001:db8:1:2:ffff::1')->post(route('login.store'), ['email' => 'a@example.com', 'password' => 'x'])->assertTooManyRequests();
        $this->fromIp('2001:db8:1:3::1')->post(route('login.store'), ['email' => 'a@example.com', 'password' => 'x'])->assertRedirect();

        $this->assertSame('2001:db8:1:2::/64', ClientIp::group('2001:db8:1:2:3:4:5:6'));
        $this->assertSame('203.0.113.7', ClientIp::group('203.0.113.7'));
        $this->assertSame('203.0.113.7', ClientIp::group('::ffff:203.0.113.7'));
        $this->assertSame('', ClientIp::group(''));
    }

    public function test_every_password_check_in_settings_shares_one_limit(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->from('/settings/profile');
        $tries = [
            fn () => $this->patch(route('profile.update'), ['name' => 'Me', 'email' => 'new@example.com', 'current_password' => 'wrong']),
            fn () => $this->delete(route('profile.destroy'), ['password' => 'wrong']),
            fn () => $this->put(route('user-password.update'), ['current_password' => 'wrong']),
        ];

        for ($i = 0; $i < TooManyTries::PER_MINUTE['password-change']; $i++) {
            $tries[$i % 3]()->assertSessionHasErrors();
        }

        foreach ($tries as $try) {
            $try()->assertTooManyRequests();
        }

        // The right password doesn't get through either.
        $this->delete(route('profile.destroy'), ['password' => 'password'])->assertTooManyRequests();
        $this->assertModelExists($user);
    }
}
