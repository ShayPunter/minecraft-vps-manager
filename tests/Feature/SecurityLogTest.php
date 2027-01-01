<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\RunStatus;
use App\Models\PasswordLink;
use App\Models\Server;
use App\Models\ServerRun;
use App\Models\User;
use App\Servers\Alerter;
use App\Servers\FileManager;
use App\Servers\LiveFiles;
use App\Support\SecurityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\TestCase;

/**
 * Card 7207: a record of logins and admin actions, and an alert on password guessing.
 */
class SecurityLogTest extends TestCase
{
    use RefreshDatabase;

    private TestHandler $written;

    private MockInterface $alerter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->written = new TestHandler;
        $logger = Log::channel('security')->getLogger();
        $this->assertInstanceOf(Logger::class, $logger);
        $logger->setHandlers([$this->written]);
        $this->alerter = $this->spy(Alerter::class);
    }

    public function test_the_files_go_after_14_days(): void
    {
        $this->assertSame('daily', config('logging.channels.security.driver'));
        $this->assertSame(14, config('logging.channels.security.max_files'));
    }

    public function test_logins_and_wrong_tries_are_written_without_what_was_typed(): void
    {
        $sam = $this->sam();

        $this->post('/login', ['email' => 'sam@example.com', 'password' => 'my-wrong-guess']);
        $this->post('/login', ['email' => 'stranger@example.com', 'password' => 'my-wrong-guess']);
        $this->post('/login', ['email' => 'sam@example.com', 'password' => 'password']);
        $this->post('/logout');

        $this->assertSame([
            ['login.failed', $sam->id],
            ['login.failed', null],
            ['login', $sam->id],
            ['logout', $sam->id],
        ], $this->lines('account'));
        $this->assertSame('127.0.0.1', $this->written->getRecords()[0]->context['ip']);
        $this->assertNothingPersonal();
    }

    public function test_a_login_over_the_limit_is_written(): void
    {
        $this->sam();

        for ($i = 0; $i < 6; $i++) {
            $this->post('/login', ['email' => 'sam@example.com', 'password' => 'wrong']);
        }

        $this->assertSame('login.too-many-tries', last($this->lines('account'))[0]);
    }

    public function test_password_and_two_factor_changes_are_written(): void
    {
        $sam = $this->sam();
        $this->actingAs($sam)->put('/settings/password', ['current_password' => 'password', 'password' => 'a-new-password', 'password_confirmation' => 'a-new-password'])->assertSessionHasNoErrors();
        $this->post(PasswordLink::issue($sam), ['password' => 'another-password', 'password_confirmation' => 'another-password'])->assertRedirect('/dashboard');

        $events = array_column($this->lines('account'), 0);
        $this->assertContains('password.changed', $events);
        $this->assertContains('password.set-with-link', $events);
        $this->assertNothingPersonal();
    }

    public function test_turning_two_factor_off_is_written(): void
    {
        $lost = User::factory()->withTwoFactor()->create();
        $this->actingAs($lost)->withSession(['auth.password_confirmed_at' => time()])->delete('/user/two-factor-authentication');
        $this->assertContains(['two-factor.off', $lost->id], $this->lines('account'));
    }

    public function test_many_wrong_tries_for_an_account_send_one_alert(): void
    {
        $sam = $this->sam();

        for ($i = 1; $i <= SecurityLog::FAILED_PER_ACCOUNT + 3; $i++) {
            // Another address each time, or the limit per address stops it first.
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])->post('/login', ['email' => 'sam@example.com', 'password' => 'wrong']);
        }

        $this->alerter->shouldHaveReceived('send')->once()
            ->withArgs(fn (string $subject, string $message): bool => $subject === 'Many failed logins for one account'
                && str_contains($message, "/admin/users/{$sam->id}/edit") && ! str_contains($message, 'sam@example.com'));
    }

    public function test_many_wrong_tries_on_the_site_send_one_alert(): void
    {
        for ($i = 1; $i <= SecurityLog::FAILED_ON_THE_SITE + 3; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])->post('/login', ['email' => "nobody{$i}@example.com", 'password' => 'wrong']);
        }

        $this->alerter->shouldHaveReceived('send')->once()->withArgs(fn (string $subject): bool => $subject === 'Many failed logins');
    }

    public function test_what_admins_do_with_accounts_is_written_by_number(): void
    {
        $admin = User::factory()->admin()->create();
        $sam = $this->sam();
        $this->actingAs($admin);

        $this->post('/admin/users', ['name' => 'Kim', 'email' => 'kim@example.com', 'role' => 'player']);
        $kim = User::query()->where('email', 'kim@example.com')->sole();
        $this->put("/admin/users/{$sam->id}", ['name' => 'Sam', 'email' => 'sam@example.com', 'role' => 'player']);
        $this->alerter->shouldNotHaveReceived('send');
        $this->put("/admin/users/{$sam->id}", ['name' => 'Sam', 'email' => 'sam@example.com', 'role' => 'admin']);
        $this->post("/admin/users/{$kim->id}/password-link");
        $this->delete("/admin/users/{$kim->id}");

        $this->assertSame([
            ['user.created', $kim->id],
            ['user.changed', $sam->id],
            ['user.changed', $sam->id],
            ['user.password-link', $kim->id],
            ['user.deleted', $kim->id],
        ], $this->lines('account'));

        $promoted = $this->written->getRecords()[2]->context;
        $this->assertSame([$admin->id, 'player', 'admin'], [$promoted['by'], $promoted['old_role'], $promoted['new_role']]);
        $this->assertNothingPersonal();
        $this->alerter->shouldHaveReceived('send')->once()->withArgs(fn (string $subject): bool => $subject === 'A new admin');
    }

    public function test_a_new_account_that_is_an_admin_sends_an_alert(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post('/admin/users', ['name' => 'Kim', 'email' => 'kim@example.com', 'role' => 'admin'])->assertSessionHasNoErrors();
        $this->alerter->shouldHaveReceived('send')->once()->withArgs(fn (string $subject): bool => $subject === 'A new admin');
    }

    public function test_the_command_that_makes_admins_is_written_and_sends_an_alert(): void
    {
        $sam = $this->sam();

        $this->artisan('app:create-admin', ['--email' => 'sam@example.com', '--no-interaction' => true])->assertSuccessful();
        // Again: nothing changes.
        $this->artisan('app:create-admin', ['--email' => 'sam@example.com', '--no-interaction' => true])->assertSuccessful();

        $this->assertSame(Role::Admin, $sam->refresh()->role);
        $this->assertSame([['user.made-admin', $sam->id]], $this->lines('account'));
        $this->alerter->shouldHaveReceived('send')->once();
    }

    public function test_server_actions_are_written_by_number(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create(['visibility' => 'link']);

        $this->actingAs($admin)->post("/admin/servers/{$server->slug}/share-link")->assertSessionHasNoErrors();
        $this->post("/admin/servers/{$server->slug}/stop");

        $this->assertSame([['server.new-share-link', $server->id], ['server.stop', $server->id]], $this->lines('server'));
        $this->assertSame($admin->id, $this->written->getRecords()[0]->context['by']);
    }

    public function test_downloads_of_logs_and_files_are_written(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::factory()->create();
        $run = new ServerRun;
        $run->server_id = $server->id;
        $run->status = RunStatus::Failed;
        $run->save();
        $local = tempnam(sys_get_temp_dir(), 'mvm');
        $files = $this->mock(FileManager::class);
        $files->shouldReceive('download')->andReturn($local);
        $files->shouldReceive('pending')->andReturn([]);
        $this->mock(LiveFiles::class)->shouldReceive('download')->andReturn($local);

        $this->actingAs($admin)->get("/admin/servers/{$server->slug}/log/download?run={$run->id}")->assertOk();
        $this->get("/admin/servers/{$server->slug}/files/download?path=world/playerdata/abc.dat")->assertDownload('abc.dat');

        $this->assertSame([['server.log-download', $server->id], ['server.file-download', $server->id]], $this->lines('server'));
        $this->assertStringNotContainsString('playerdata', (string) json_encode($this->written->getRecords()));
    }

    private function sam(): User
    {
        return User::factory()->create(['name' => 'Sam Secretname', 'email' => 'sam@example.com']);
    }

    /**
     * @return list<array{string, mixed}>
     */
    private function lines(string $key): array
    {
        return array_map(fn ($record): array => [$record->message, $record->context[$key] ?? null], array_values($this->written->getRecords()));
    }

    private function assertNothingPersonal(): void
    {
        $all = (string) json_encode($this->written->getRecords());

        foreach (['example.com', 'Secretname', 'my-wrong-guess', 'a-new-password', 'another-password', 'password-link/'] as $text) {
            $this->assertStringNotContainsString($text, $all);
        }
    }
}
