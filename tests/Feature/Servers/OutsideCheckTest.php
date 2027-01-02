<?php

namespace Tests\Feature\Servers;

use App\Servers\OutsideCheck;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class OutsideCheckTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://uptime.example.com/api/push/s3cr3t-token?status=up&msg=OK&ping=';

    private function check(): OutsideCheck
    {
        return $this->app->make(OutsideCheck::class);
    }

    private function afterWatchdogPass(int $exitCode): void
    {
        $watch = collect($this->app->make(Schedule::class)->events())
            ->firstOrFail(fn (Event $event): bool => str_contains((string) $event->command, 'servers:watch'));

        $watch->finish($this->app, $exitCode);
    }

    public function test_every_watchdog_pass_sends_the_signal_also_one_that_went_wrong(): void
    {
        config(['minecraft.outside_check_url' => self::URL]);
        Http::fake(['uptime.example.com/*' => Http::response(['ok' => true])]);

        $this->afterWatchdogPass(0);
        // The app alerts about this one itself; the scheduler is alive.
        $this->afterWatchdogPass(1);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === self::URL);
    }

    public function test_without_an_address_nothing_is_sent(): void
    {
        Http::fake();

        $this->afterWatchdogPass(0);

        $this->assertNull($this->check()->signal());
        Http::assertNothingSent();
    }

    public function test_a_service_that_is_away_is_logged_once_an_hour_without_the_address(): void
    {
        config(['minecraft.outside_check_url' => self::URL]);
        Http::fake(['*' => Http::failedConnection('cURL error 28 for '.self::URL)]);
        Log::spy();

        $this->check()->afterWatch();
        $this->check()->afterWatch();

        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message): bool => str_contains($message, "Couldn't connect to uptime.example.com") && ! str_contains($message, 's3cr3t')
        );

        $this->travel(61)->minutes();
        $this->check()->afterWatch();
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_it_says_what_the_service_answered(): void
    {
        config(['minecraft.outside_check_url' => self::URL]);
        Http::fake(['*' => Http::sequence()
            ->push(['ok' => false, 'msg' => 'Monitor not found or not active.'], 404)
            ->push(['ok' => false])
            ->push('fine')]);

        $this->assertSame('uptime.example.com answered HTTP 404.', $this->check()->signal());
        $this->assertSame("uptime.example.com didn't accept it. Check that the monitor is active.", $this->check()->signal());
        $this->assertNull($this->check()->signal(), 'Other services answer with plain text.');
    }

    public function test_only_https_addresses_are_called(): void
    {
        Http::fake();

        foreach (['http://uptime.example.com/api/push/s3cr3t', 'uptime.example.com/api/push/s3cr3t'] as $url) {
            config(['minecraft.outside_check_url' => $url]);
            $problem = (string) $this->check()->signal();
            $this->assertStringContainsString('https://', $problem);
            $this->assertStringNotContainsString('s3cr3t', $problem);
        }

        Http::assertNothingSent();
    }
}
