<?php

namespace App\Console\Commands;

use App\Cloud\CloudException;
use App\Cloud\CloudProvider;
use App\Dns\Dns;
use App\Enums\Role;
use App\Jobs\QueueHeartbeat;
use App\Models\Server;
use App\Models\User;
use App\Servers\AlertWebhook;
use App\Servers\OutsideCheck;
use App\Servers\SshKeyPair;
use App\Support\Heartbeat;
use App\WorldStorage\StorageUnavailable;
use App\WorldStorage\WorldStorage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Checks a Forge install is ready to start real servers (#5285): Hetzner token (one
 * read-only call), SSH key making, the queue worker, the scheduler, an admin, world storage
 * (a real connection test, #5288) and where alerts go. Prints what's missing and how to fix it; never prints a secret. Exit 1 when
 * anything fails, so it can gate a deploy too.
 */
#[Signature('app:doctor {--wait=15 : Seconds to wait for the queue worker to run a test job}')]
#[Description('Check the Hetzner token, SSH keys, queue worker, scheduler, world storage and alerts')]
class Doctor extends Command
{
    /** @var list<array{string, string, string}> */
    private array $rows = [];

    public function handle(CloudProvider $cloud, WorldStorage $storage, Dns $dns): int
    {
        $this->checkAppUrl();
        $this->checkHetzner($cloud);
        $this->checkSshKeys();
        $this->checkQueue();
        $this->checkScheduler();
        $this->checkOutsideCheck();
        $this->checkAdmins();
        $this->checkWorldStorage($storage);
        $this->checkDns($dns);
        $this->checkWaker($dns);
        $this->checkAlerts();

        $this->table(['', 'Check', 'Details'], $this->rows);

        $failed = count(array_filter($this->rows, fn (array $row): bool => $row[0] === 'FAIL'));

        if ($failed > 0) {
            $this->components->error("{$failed} check(s) failed. Fix them and run app:doctor again.");

            return self::FAILURE;
        }

        $this->components->info('Ready to start servers.');

        return self::SUCCESS;
    }

    private function row(string $status, string $check, string $details): void
    {
        $this->rows[] = [$status, $check, $details];
    }

    private function checkAppUrl(): void
    {
        $url = (string) config('app.url');

        str_starts_with($url, 'https://')
            ? $this->row('OK', 'APP_URL', $url)
            : $this->row('WARN', 'APP_URL', "{$url} isn't https. Set APP_URL=https://… in the Forge environment.");
    }

    private function checkHetzner(CloudProvider $cloud): void
    {
        $token = config('services.hetzner.token');

        if (! is_string($token) || $token === '') {
            $this->row('FAIL', 'Hetzner token', 'HETZNER_TOKEN is empty. Create a Read & Write API token in the Hetzner Cloud project (Security → API tokens).');

            return;
        }

        try {
            $count = count($cloud->locations());
            $this->row('OK', 'Hetzner token', "Works (read-only call: {$count} locations).");
        } catch (CloudException $e) {
            $this->row('FAIL', 'Hetzner token', "Hetzner refused it: {$e->getMessage()}");
        }
    }

    /**
     * Each VPS gets a key pair the app makes itself (#5324): nothing to set up, but check PHP
     * can make one here, since every start would fail without it.
     */
    private function checkSshKeys(): void
    {
        try {
            SshKeyPair::generate('mvm-doctor');
            $this->row('OK', 'SSH keys', 'Made by the app for each VPS and deleted with it. Nothing to set up.');
        } catch (Throwable $e) {
            $this->row('FAIL', 'SSH keys', "The app can't make an ed25519 key pair here: {$e->getMessage()}");
        }
    }

    private function checkQueue(): void
    {
        $connection = (string) config('queue.default');

        if ($connection === 'sync') {
            $this->row('WARN', 'Queue worker', 'QUEUE_CONNECTION=sync: starts and stops run inside the web request and can time out. Use database and a Forge queue worker.');

            return;
        }

        $sent = now()->subSecond();
        QueueHeartbeat::dispatch();
        $deadline = microtime(true) + max(0, (int) $this->option('wait'));

        do {
            $last = Heartbeat::last(Heartbeat::QUEUE);

            if ($last !== null && $last->greaterThanOrEqualTo($sent)) {
                $this->row('OK', 'Queue worker', "Ran a test job on the {$connection} queue.");

                return;
            }

            usleep(500_000);
        } while (microtime(true) < $deadline);

        $this->row('FAIL', 'Queue worker', "No worker ran a test job on the {$connection} queue within {$this->option('wait')} s. Add a Forge queue worker (connection {$connection}, timeout 660).");
    }

    private function checkScheduler(): void
    {
        $last = Heartbeat::last(Heartbeat::SCHEDULER);

        if ($last !== null && $last->greaterThan(now()->subMinutes(3))) {
            $this->row('OK', 'Scheduler', "servers:watch ran {$last->diffForHumans()}.");

            return;
        }

        $this->row('FAIL', 'Scheduler', ($last === null ? "servers:watch hasn't run yet." : "servers:watch last ran {$last->diffForHumans()}.")
            .' Turn on the Laravel scheduler for this site in Forge (it runs schedule:run every minute).');
    }

    /** Optional (#9347), so a WARN at most. */
    private function checkOutsideCheck(): void
    {
        $check = app(OutsideCheck::class);

        if ($check->host() === null) {
            $this->row('OK', 'Outside check', 'Not used (no MVM_OUTSIDE_CHECK_URL). Nobody warns when the whole scheduler stops.');

            return;
        }

        $problem = $check->signal();

        $problem === null
            ? $this->row('OK', 'Outside check', "{$check->host()} got a signal. It gets one every minute.")
            : $this->row('WARN', 'Outside check', $problem);
    }

    /**
     * Wake on join (#5620) is optional, so a WARN at most: without the waker, joining a stopped
     * server's name just fails, and the website still starts it.
     */
    private function checkWaker(Dns $dns): void
    {
        $address = $dns->wakerAddress();
        $waking = Server::query()->where('wake_on_join', true)->whereNotNull('subdomain')->count();

        if ($address === null) {
            $waking > 0
                ? $this->row('WARN', 'Waker', "{$waking} server(s) wake on join, but Admin → DNS has no waker address.")
                : $this->row('OK', 'Waker', 'Not used (no waker address in Admin → DNS). Optional.');

            return;
        }

        $last = Heartbeat::last(Heartbeat::WAKER);

        $last !== null && $last->greaterThan(now()->subMinutes(3))
            ? $this->row('OK', 'Waker', "servers:waker was listening {$last->diffForHumans()}; {$waking} server(s) wake on join at {$address}.")
            : $this->row('WARN', 'Waker', ($last === null ? "servers:waker hasn't run yet." : "servers:waker last ran {$last->diffForHumans()}.")
                ." Add a Forge daemon `php artisan servers:waker` and open TCP port 25565 in the server's firewall, or joins to {$address} fail.");
    }

    private function checkAdmins(): void
    {
        $admins = User::query()->where('role', Role::Admin)->count();

        $admins > 0
            ? $this->row('OK', 'Admin', "{$admins} admin account(s).")
            : $this->row('FAIL', 'Admin', 'No admin yet. Run: php artisan app:create-admin --name="…" --email=…');
    }

    /**
     * Starts are refused without world storage (#5288). A real connection test, the same one
     * Admin → World storage runs (writes and deletes a small file), against the pinned host key.
     */
    private function checkWorldStorage(WorldStorage $storage): void
    {
        try {
            $settings = $storage->settings();
        } catch (StorageUnavailable $e) {
            $this->row('FAIL', 'World storage', $e->getMessage().' Servers can\'t start until it works: set it up in Admin → World storage.');

            return;
        }

        $where = strtoupper($settings->driver)." {$settings->username}@{$settings->host}:{$settings->port}, base folder {$settings->root}"
            .($storage->source() === 'env' ? ' (from the env)' : '');
        $test = $storage->test($settings, $settings->hostKey, false);

        $test->ok
            ? $this->row('OK', 'World storage', "{$where}: connected and writable.")
            : $this->row('FAIL', 'World storage', "{$where}: {$test->message}");
    }

    /**
     * Optional (#5338), so never a FAIL: without it players use the IP. When it's set up, the
     * same test as Admin → DNS (a TXT record made and deleted).
     */
    private function checkDns(Dns $dns): void
    {
        $zone = $dns->zone();

        if ($zone === null) {
            $this->row('WARN', 'DNS', ((string) $dns->problem()).' Optional: set it up in Admin → DNS to give servers a name.');

            return;
        }

        $error = $dns->test($zone);

        $error === null
            ? $this->row('OK', 'DNS', "The token can edit {$zone->domain}'s DNS.")
            : $this->row('WARN', 'DNS', "{$zone->domain}: {$error} Servers still start; players use the IP.");
    }

    private function checkAlerts(): void
    {
        $address = config('minecraft.alert_mail');
        $mailer = (string) config('mail.default');
        $webhook = app(AlertWebhook::class);
        $to = is_string($address) && $address !== '' ? $address : 'every admin';
        $extra = $webhook->source() !== null ? ', and the webhook'.($webhook->host() !== null ? " at {$webhook->host()}" : ' (it can\'t be read any more: paste it again in Admin → Alerts)') : '';

        in_array($mailer, ['log', 'array'], true)
            ? $this->row('WARN', 'Alerts', "MAIL_MAILER={$mailer}: alert mails only reach the log{$extra}. Set the MAIL_* values, or a webhook in Admin → Alerts.")
            : $this->row('OK', 'Alerts', "Mail to {$to} ({$mailer}){$extra}.");
    }
}
