<?php

namespace Tests\Feature\Servers;

use App\Models\AlertSetting;
use App\Models\User;
use App\Notifications\ServerAlert;
use App\Servers\Alerter;
use App\Servers\AlertWebhook;
use App\WorldStorage\Links\PinnedHttpsFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Admin → Alerts (#6545): a webhook besides the alert mails.
 */
class AlertWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const DISCORD = 'https://discord.com/api/webhooks/1/secret-token';

    private const OTHER = 'https://hooks.example.com/in/secret-token';

    private User $admin;

    /** @var list<string> */
    private array $addresses = ['93.184.215.14'];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['minecraft.alert_mail' => 'alerts@example.com', 'minecraft.alert_discord_webhook' => null]);
        $this->app->bind(AlertWebhook::class, fn (): AlertWebhook => new AlertWebhook(new PinnedHttpsFetcher(fn (string $host): array => $this->addresses)));
        $this->admin = User::factory()->admin()->create(['name' => 'Ada']);
        $this->actingAs($this->admin);
    }

    private function save(string $url): void
    {
        $this->put('/admin/alerts', ['webhook_url' => $url])->assertRedirect('/admin/alerts')->assertSessionHasNoErrors();
    }

    private function alert(): void
    {
        $this->app->make(Alerter::class)->send("Survival didn't start", 'No room.', 'Survival');
    }

    public function test_the_address_is_stored_encrypted_and_only_its_host_comes_back(): void
    {
        $this->save(self::DISCORD);

        $this->assertStringNotContainsString('secret-token', (string) DB::table('alert_settings')->value('webhook_url'));
        $this->assertArrayNotHasKey('webhook_url', AlertSetting::query()->sole()->toArray());
        $page = $this->get('/admin/alerts')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/alerts/Edit')
            ->where('webhook.source', 'page')->where('webhook.host', 'discord.com')->where('mail.to', ['alerts@example.com']));
        $this->assertStringNotContainsString('secret-token', (string) $page->getContent());

        // A second save replaces it.
        $this->save(self::OTHER);
        $this->assertSame(self::OTHER, AlertSetting::query()->sole()->webhook_url);
    }

    public function test_discord_gets_a_message_and_any_other_address_the_json(): void
    {
        Http::fake(['*' => Http::response(null, 204)]);
        $this->travelTo('2026-12-24 02:00:00');

        $this->save(self::DISCORD);
        $this->alert();
        Http::assertSent(fn (Request $request): bool => $request->url() === self::DISCORD
            && $request->data() === ['content' => "**Survival didn't start**\nNo room.", 'allowed_mentions' => ['parse' => []]]);

        $this->save(self::OTHER);
        $this->alert();
        Http::assertSent(fn (Request $request): bool => $request->url() === self::OTHER
            && $request->data() === ['title' => "Survival didn't start", 'message' => 'No room.', 'server' => 'Survival', 'time' => '2026-12-24T02:00:00+00:00']);
        Notification::assertSentOnDemandTimes(ServerAlert::class, 2);
    }

    public function test_the_connection_goes_to_the_address_that_was_checked(): void
    {
        $options = [];
        Http::fake(function (Request $request, array $given) use (&$options) {
            $options = $given;

            return Http::response(null, 204);
        });
        $this->save('https://hooks.example.com:8443/in');
        $this->alert();

        $this->assertSame(['hooks.example.com:8443:93.184.215.14'], $options['curl'][CURLOPT_RESOLVE] ?? null);
        $this->assertFalse($options['allow_redirects']);
    }

    public function test_private_addresses_and_http_are_refused_also_after_saving(): void
    {
        Http::fake();

        foreach (['http://hooks.example.com/x', 'https://127.0.0.1/x', 'https://169.254.169.254/x', 'https://[::1]/x', 'https://user:pass@hooks.example.com/x', 'nonsense', ''] as $url) {
            $this->put('/admin/alerts', ['webhook_url' => $url])->assertSessionHasErrors('webhook_url');
        }

        $this->addresses = ['93.184.215.14', '10.0.0.5'];
        $this->put('/admin/alerts', ['webhook_url' => self::OTHER])->assertSessionHasErrors(['webhook_url' => "hooks.example.com points at a private or local address, which isn't allowed."]);
        $this->assertSame(0, AlertSetting::query()->count());

        // The name is pointed somewhere private later.
        $this->addresses = ['93.184.215.14'];
        $this->save(self::OTHER);
        $this->addresses = ['10.0.0.5'];
        $this->alert();
        $this->post('/admin/alerts/test')->assertSessionHasErrors('test');
        Http::assertNothingSent();
        Notification::assertSentOnDemandTimes(ServerAlert::class, 1);
    }

    public function test_the_test_alert_says_whether_it_arrived(): void
    {
        $this->post('/admin/alerts/test')->assertSessionHasErrors(['test' => 'Save a webhook first.']);

        $answer = Http::response(null, 204);
        Http::fake(function () use (&$answer) {
            return is_callable($answer) ? $answer() : $answer;
        });
        $this->save(self::DISCORD);
        $this->post('/admin/alerts/test')->assertSessionHasNoErrors()->assertInertiaFlash('toast.message', 'The test alert arrived at discord.com.');
        Notification::assertNothingSent();

        $answer = Http::response(['message' => 'Unknown Webhook'], 404);
        $this->post('/admin/alerts/test')->assertSessionHasErrors(['test' => "The test alert didn't arrive. discord.com says there's no such webhook (HTTP 404)."]);

        $answer = Http::response(null, 302, ['Location' => 'https://10.0.0.5/']);
        $this->post('/admin/alerts/test')->assertSessionHasErrors(['test' => "The test alert didn't arrive. discord.com answered HTTP 302."]);

        $answer = fn () => throw new ConnectionException('cURL error 28: timed out for '.self::DISCORD);
        $this->post('/admin/alerts/test')->assertSessionHasErrors(['test' => "The test alert didn't arrive. Couldn't connect to discord.com, or it didn't answer within 10 seconds."]);
    }

    public function test_a_failed_post_never_logs_the_address(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });
        Http::fake(fn () => throw new ConnectionException('cURL error 28: timed out for '.self::DISCORD));
        $this->save(self::DISCORD);
        $this->alert();

        $this->assertStringContainsString("Couldn't post the alert to the webhook: Couldn't connect to discord.com", implode("\n", $logged));
        $this->assertStringNotContainsString('secret-token', implode("\n", $logged));
        Notification::assertSentOnDemandTimes(ServerAlert::class, 1);
    }

    public function test_the_environment_setting_counts_while_the_page_is_empty(): void
    {
        config(['minecraft.alert_discord_webhook' => 'https://discord.example/api/webhooks/9/env']);
        Http::fake(['*' => Http::response(null, 204)]);
        $this->get('/admin/alerts')->assertInertia(fn (AssertableInertia $page) => $page->where('webhook.source', 'env')->where('webhook.host', 'discord.example'));

        $this->alert();
        $this->save(self::OTHER);
        $this->alert();
        $this->delete('/admin/alerts')->assertInertiaFlash('toast.message', 'Removed. Alerts go to the webhook in the environment settings again.');
        $this->alert();

        $this->assertSame(['https://discord.example/api/webhooks/9/env', self::OTHER, 'https://discord.example/api/webhooks/9/env'],
            Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->all());
    }

    public function test_an_address_from_another_app_key_is_said_and_mail_still_goes(): void
    {
        $this->save(self::DISCORD);
        DB::table('alert_settings')->update(['webhook_url' => 'from another key']);
        Http::fake();

        $this->get('/admin/alerts')->assertInertia(fn (AssertableInertia $page) => $page->where('webhook.source', 'page')->where('webhook.host', null));
        $this->post('/admin/alerts/test')->assertSessionHasErrors('test');
        $this->alert();
        Http::assertNothingSent();
        Notification::assertSentOnDemandTimes(ServerAlert::class, 1);
        $this->save(self::OTHER);
        $this->assertSame(self::OTHER, AlertSetting::query()->sole()->webhook_url);
    }

    public function test_only_admins_reach_it(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/admin/alerts')->assertNotFound();
        $this->put('/admin/alerts', ['webhook_url' => self::DISCORD])->assertNotFound();
        $this->delete('/admin/alerts')->assertNotFound();
        $this->post('/admin/alerts/test')->assertNotFound();
    }
}
