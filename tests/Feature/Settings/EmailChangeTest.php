<?php

namespace Tests\Feature\Settings;

use App\Models\EmailChange;
use App\Models\User;
use App\Notifications\ConfirmNewEmail;
use App\Notifications\EmailChangeRequested;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Card 7179: a new email address counts once the link sent to it is opened.
 */
class EmailChangeTest extends TestCase
{
    use RefreshDatabase;

    private User $sam;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->sam = User::factory()->create(['name' => 'Sam', 'email' => 'old@example.com']);
    }

    public function test_the_old_address_stays_until_the_link_is_opened(): void
    {
        $url = $this->ask('New@Example.com');

        $this->assertSame('old@example.com', $this->sam->refresh()->email);
        $this->assertNotNull($this->sam->email_verified_at);
        $this->get('/settings/profile')->assertInertia(fn (Assert $page) => $page->where('newEmail', 'new@example.com'));

        $this->get($url)->assertRedirect('/settings/profile');

        $this->assertSame('new@example.com', $this->sam->refresh()->email);
        $this->assertNotNull($this->sam->email_verified_at);
        $this->assertSame(0, EmailChange::query()->count());
        $this->get('/settings/profile')->assertInertia(fn (Assert $page) => $page->where('newEmail', null));
    }

    public function test_both_addresses_get_a_mail_and_neither_names_the_other(): void
    {
        $url = $this->ask('new@example.com');

        Notification::assertSentTo($this->sam, EmailChangeRequested::class, function (EmailChangeRequested $notice): bool {
            $mail = $notice->toMail($this->sam)->render()->toHtml();

            return ! str_contains($mail, 'new@example.com') && str_contains($mail, '/settings/security');
        });
        Notification::assertSentOnDemand(ConfirmNewEmail::class, function (ConfirmNewEmail $confirm, array $channels, AnonymousNotifiable $to) use ($url): bool {
            $mail = $confirm->toMail($to)->render()->toHtml();

            return $to->routes === ['mail' => 'new@example.com']
                && str_contains($mail, $url)
                && ! str_contains($mail, 'old@example.com')
                && ! str_contains($mail, 'Sam');
        });
    }

    public function test_the_link_needs_the_accounts_own_login(): void
    {
        $url = $this->ask('new@example.com');

        $this->post('/logout');
        $this->get($url)->assertRedirect('/login');

        $this->actingAs(User::factory()->create())->get($url)->assertRedirect('/settings/profile');
        $this->assertSame('old@example.com', $this->sam->refresh()->email);

        // It still works for its owner.
        $this->actingAs($this->sam)->get($url);
        $this->assertSame('new@example.com', $this->sam->refresh()->email);
    }

    public function test_after_logging_in_the_link_goes_on(): void
    {
        $url = $this->ask('new@example.com');

        $this->post('/logout');
        $this->get($url)->assertRedirect('/login');
        $this->post('/login', ['email' => 'old@example.com', 'password' => 'password'])->assertRedirect($url);
    }

    public function test_the_link_is_too_old_after_a_day(): void
    {
        $url = $this->ask('new@example.com');

        $this->travel(EmailChange::HOURS)->hours();
        $this->get('/settings/profile')->assertInertia(fn (Assert $page) => $page->where('newEmail', null));
        $this->get($url)->assertRedirect('/settings/profile');

        $this->assertSame('old@example.com', $this->sam->refresh()->email);
    }

    public function test_asking_again_turns_the_first_link_off(): void
    {
        $first = $this->ask('first@example.com');
        $second = $this->ask('second@example.com');

        $this->get($first);
        $this->assertSame('old@example.com', $this->sam->refresh()->email);
        $this->get($second);
        $this->assertSame('second@example.com', $this->sam->refresh()->email);
    }

    public function test_an_address_taken_in_the_meantime_is_refused(): void
    {
        $url = $this->ask('new@example.com');
        User::factory()->create(['email' => 'new@example.com']);

        $this->get($url)->assertRedirect('/settings/profile');

        $this->assertSame('old@example.com', $this->sam->refresh()->email);
    }

    public function test_it_can_be_cancelled(): void
    {
        $url = $this->ask('new@example.com');

        $this->delete('/settings/profile/new-email')->assertRedirect('/settings/profile');
        $this->get($url);

        $this->assertSame('old@example.com', $this->sam->refresh()->email);
    }

    public function test_a_new_password_stops_it(): void
    {
        $url = $this->ask('new@example.com');

        $this->sam->refresh()->update(['password' => 'my-own-new-password']);
        $this->assertSame(0, EmailChange::query()->count());

        $this->actingAs($this->sam)->get($url);
        $this->assertSame('old@example.com', $this->sam->refresh()->email);
    }

    public function test_an_address_an_admin_sets_stops_it(): void
    {
        $this->ask('new@example.com');

        $this->sam->refresh()->update(['email' => 'by-admin@example.com']);

        $this->assertSame(0, EmailChange::query()->count());
    }

    public function test_it_needs_the_password(): void
    {
        $this->actingAs($this->sam)
            ->patch('/settings/profile', ['name' => 'Sam', 'email' => 'new@example.com', 'current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');

        $this->assertSame(0, EmailChange::query()->count());
        Notification::assertNothingSent();
    }

    public function test_a_new_name_alone_sends_nothing(): void
    {
        $this->actingAs($this->sam)
            ->patch('/settings/profile', ['name' => 'Samantha', 'email' => 'old@example.com'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Samantha', $this->sam->refresh()->name);
        Notification::assertNothingSent();
    }

    /**
     * The link in the mail to the new address.
     */
    private function ask(string $email): string
    {
        $this->actingAs($this->sam)
            ->patch('/settings/profile', ['name' => 'Sam', 'email' => $email, 'current_password' => 'password'])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/settings/profile');

        $url = null;
        Notification::assertSentOnDemand(ConfirmNewEmail::class, function (ConfirmNewEmail $confirm) use (&$url): bool {
            $url = $confirm->url;

            return true;
        });

        return (string) $url;
    }
}
