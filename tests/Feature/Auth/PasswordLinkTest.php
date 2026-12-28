<?php

namespace Tests\Feature\Auth;

use App\Models\PasswordLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * One-time links to choose a password (#6768).
 */
class PasswordLinkTest extends TestCase
{
    use RefreshDatabase;

    private const NEW = ['password' => 'my-own-password', 'password_confirmation' => 'my-own-password'];

    public function test_a_new_account_gets_a_link_and_no_password_anybody_knows(): void
    {
        // The list is by name: a random one can come after Sam.
        $this->actingAs(User::factory()->admin()->create(['name' => 'Admin']))
            ->post('/admin/users', ['name' => 'Sam', 'email' => 'sam@example.com', 'role' => 'player', 'password' => 'typed-by-admin', 'password_confirmation' => 'typed-by-admin'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('passwordLink');

        $sam = User::query()->where('email', 'sam@example.com')->firstOrFail();
        $this->assertTrue($sam->awaiting_password);
        $this->assertFalse(Hash::check('typed-by-admin', $sam->password));
        $this->assertNotNull($sam->passwordLink);

        $this->get('/admin/users')->assertInertia(fn (Assert $page) => $page->where('users.1.awaiting_password', true));
    }

    public function test_the_link_sets_the_password_logs_in_and_works_once(): void
    {
        $sam = $this->awaiting();
        $url = PasswordLink::issue($sam);

        // Opening it (a chat app's preview does too) uses nothing up.
        foreach ([1, 2] as $ignored) {
            $this->get($url)->assertOk()
                ->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertInertia(fn (Assert $page) => $page
                    ->component('auth/PasswordLink')
                    ->where('account', ['name' => $sam->name, 'email' => $sam->email])
                    ->where('signedInAs', null));
        }

        $this->post($url, self::NEW)->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($sam);
        $sam->refresh();
        $this->assertTrue(Hash::check('my-own-password', $sam->password));
        $this->assertFalse($sam->awaiting_password);
        $this->assertSame(0, PasswordLink::query()->count());

        $this->post($url, ['password' => 'somebody-else', 'password_confirmation' => 'somebody-else'])->assertRedirect($url);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('account', null));
        $this->assertTrue(Hash::check('my-own-password', (string) $sam->fresh()?->password));
    }

    public function test_a_refused_password_leaves_the_link_working(): void
    {
        $url = PasswordLink::issue($this->awaiting());

        $this->post($url, ['password' => 'one-password', 'password_confirmation' => 'other-password'])->assertSessionHasErrors('password');
        $this->post($url, ['password' => ['x'], 'password_confirmation' => ['x']])->assertSessionHasErrors('password');
        $this->post($url)->assertSessionHasErrors('password');
        $this->assertGuest();

        $this->post($url, self::NEW)->assertRedirect('/dashboard');
    }

    public function test_it_expires_after_seven_days(): void
    {
        $sam = $this->awaiting();
        $url = PasswordLink::issue($sam);

        $this->travel(7 * 24 * 60 - 1)->minutes();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->has('account.email'));

        $this->travel(2)->minutes();
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('account', null));
        $this->post($url, self::NEW)->assertRedirect($url);
        $this->assertGuest();
        $this->assertTrue($sam->fresh()?->awaiting_password);
    }

    public function test_a_new_link_turns_the_old_one_off_and_the_password_works_until_then(): void
    {
        $sam = User::factory()->create(['password' => 'old-password']);
        $old = PasswordLink::issue($sam);

        $this->actingAs(User::factory()->admin()->create())
            ->post("/admin/users/{$sam->id}/password-link")
            ->assertRedirect("/admin/users/{$sam->id}/edit")
            ->assertInertiaFlash('passwordLink');

        $this->get($old)->assertInertia(fn (Assert $page) => $page->where('account', null));
        $this->assertSame(1, PasswordLink::query()->count());
        $this->assertFalse($sam->fresh()?->awaiting_password);
        $this->assertTrue(Hash::check('old-password', (string) $sam->fresh()?->password));
    }

    public function test_the_link_is_shown_once_and_only_its_hash_is_stored(): void
    {
        $sam = $this->awaiting();
        $url = PasswordLink::issue($sam);
        $token = basename($url);

        $link = PasswordLink::query()->firstOrFail();
        $this->assertSame(hash('sha256', $token), $link->token_hash);
        $this->assertArrayNotHasKey('token_hash', $link->toArray());

        $this->actingAs(User::factory()->admin()->create())
            ->get("/admin/users/{$sam->id}/edit")
            ->assertInertia(fn (Assert $page) => $page
                ->where('editing.awaiting_password', true)
                ->has('editing.link_expires_at'))
            ->assertDontSee($token);
    }

    public function test_players_guests_and_your_own_account_get_no_link(): void
    {
        $sam = $this->awaiting();
        $this->post("/admin/users/{$sam->id}/password-link")->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->post("/admin/users/{$sam->id}/password-link")->assertNotFound();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post("/admin/users/{$admin->id}/password-link")->assertForbidden();
        $this->assertSame(0, PasswordLink::query()->count());
    }

    public function test_the_second_factor_is_still_asked_for(): void
    {
        $sam = User::factory()->withTwoFactor()->create();

        $this->post(PasswordLink::issue($sam), self::NEW)->assertRedirect('/login');

        $this->assertGuest();
        $this->assertTrue(Hash::check('my-own-password', (string) $sam->fresh()?->password));
    }

    public function test_an_admin_who_tries_the_link_is_told_and_then_logged_out(): void
    {
        $admin = User::factory()->admin()->create();
        $sam = $this->awaiting();
        $url = PasswordLink::issue($sam);

        $this->actingAs($admin)->get($url)->assertInertia(fn (Assert $page) => $page->where('signedInAs', $admin->email));
        $this->post($url, self::NEW)->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($sam);
        $this->get('/dashboard')->assertOk();
    }

    public function test_a_password_set_another_way_ends_the_link(): void
    {
        $sam = $this->awaiting();
        $url = PasswordLink::issue($sam);

        // As the reset by email and Settings do.
        $sam->forceFill(['password' => 'from-a-reset'])->save();

        $this->assertFalse($sam->fresh()?->awaiting_password);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('account', null));

        // Any other change leaves a link alone.
        $url = PasswordLink::issue($sam);
        $sam->update(['name' => 'Samuel']);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('account.name', 'Samuel'));
    }

    public function test_a_deleted_account_takes_its_link_along(): void
    {
        $sam = $this->awaiting();
        $url = PasswordLink::issue($sam);
        $sam->delete();

        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('account', null));
        $this->get('/password-link/too-short')->assertNotFound();
    }

    public function test_too_many_tries_are_said_next_to_the_field(): void
    {
        $url = PasswordLink::issue($this->awaiting());

        for ($i = 0; $i < 10; $i++) {
            $this->from($url)->post($url, ['password' => 'x']);
        }

        $this->from($url)->post($url, self::NEW)->assertRedirect($url)
            ->assertSessionHasErrors(['password' => 'Too many tries. Wait a minute.']);
        $this->assertGuest();
    }

    private function awaiting(): User
    {
        $user = User::factory()->create();
        $user->awaiting_password = true;
        $user->save();

        return $user;
    }
}
