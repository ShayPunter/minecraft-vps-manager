<?php

namespace Database\Seeders;

use App\Models\EmailChange;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Accounts for the Playwright suite (tests/e2e). Every password is "password".
 * Add new records at the end: earlier specs rely on these ids.
 */
class E2ESeeder extends Seeder
{
    public function run(): void
    {
        User::factory()->admin()->create([
            'name' => 'Alex Admin',
            'email' => 'admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        User::factory()->create([
            'name' => 'Pat Player',
            'email' => 'player@example.com',
            'created_at' => now()->subYear(),
        ]);

        // servers.spec (accounts.spec deletes Pat).
        User::factory()->create([
            'name' => 'Robin Starter',
            'email' => 'starter@example.com',
            'created_at' => now()->subYear(),
        ]);

        // server-types.spec: its own admin, so the suite stays under Fortify's
        // 5 logins a minute per email for admin@example.com (#5321).
        User::factory()->admin()->create([
            'name' => 'Casey Catalog',
            'email' => 'catalog-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // admin-world-storage.spec (#5288), its own admin for the same reason.
        User::factory()->admin()->create([
            'name' => 'Sam Storage',
            'email' => 'storage-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // dns.spec (#5338), its own admin for the same reason.
        User::factory()->admin()->create([
            'name' => 'Dana DNS',
            'email' => 'dns-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // server-log.spec (#5367), its own admin for the same reason.
        User::factory()->admin()->create([
            'name' => 'Lee Logs',
            'email' => 'log-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // software.spec (#5351), its own admin for the same reason.
        User::factory()->admin()->create([
            'name' => 'Pat Paper',
            'email' => 'software-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // server-config.spec (#5377), its own admin for the same reason.
        User::factory()->admin()->create([
            'name' => 'Casey Config',
            'email' => 'config-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // servers.spec's link-only test (#5462): a fifth admin@example.com login in a
        // minute trips Fortify's limit on a fast runner, so it has its own admin.
        User::factory()->admin()->create([
            'name' => 'Sam Share',
            'email' => 'share-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // modpack.spec (#5352), its own admin for Fortify's login limit.
        User::factory()->admin()->create([
            'name' => 'Morgan Modpack',
            'email' => 'modpack-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // account-hardening.spec (#5532): a player whose email the spec changes.
        User::factory()->create([
            'name' => 'Harper Hardening',
            'email' => 'hardening@example.com',
            'created_at' => now()->subYear(),
        ]);

        // two-factor.spec (#5432): the 2FA challenge's code input (vue-input-otp), typed and
        // pasted. One user and secret each: Fortify refuses a code that was used in the last
        // minute by anyone (its replay cache is keyed by the code alone).
        foreach (self::TOTP_SECRETS as $email => $secret) {
            User::factory()->create([
                'name' => 'Tess Totp',
                'email' => $email,
                'created_at' => now()->subYear(),
                'two_factor_secret' => encrypt($secret),
                'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
                'two_factor_confirmed_at' => now()->subYear(),
            ]);
        }

        // waker.spec (#5620), its own admin for Fortify's login limit.
        User::factory()->admin()->create([
            'name' => 'Wren Waker',
            'email' => 'waker-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // performance.spec (#5753): one admin per test, for Fortify's login limit.
        foreach (['polls', 'log', 'layout'] as $name) {
            User::factory()->admin()->create([
                'name' => 'Perry '.ucfirst($name),
                'email' => "perf-{$name}-admin@example.com",
                'created_at' => now()->subYear(),
            ]);
        }

        // world-import.spec (#6092), its own admin for Fortify's login limit.
        User::factory()->admin()->create([
            'name' => 'Ida Import',
            'email' => 'import-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // world-direct-upload.spec (#6093), its own admin for Fortify's login limit.
        User::factory()->admin()->create([
            'name' => 'Dee Direct',
            'email' => 'direct-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // world-link-import.spec (#6094), its own admin for Fortify's login limit.
        User::factory()->admin()->create([
            'name' => 'Lin Link',
            'email' => 'link-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // upload-limits.spec (#6092 follow-up), its own admin for Fortify's login limit.
        User::factory()->admin()->create([
            'name' => 'Uma Upload',
            'email' => 'upload-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // fallback-locations.spec (Shay, Nov 29), its own admin for Fortify's login limit.
        User::factory()->admin()->create([
            'name' => 'Fay Fallback',
            'email' => 'fallback-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // version-update.spec (#6115): one admin per test, for the limits on logins and starts.
        foreach (['update', 'update-fails'] as $name) {
            User::factory()->admin()->create([
                'name' => 'Una '.ucfirst($name),
                'email' => "{$name}-admin@example.com",
                'created_at' => now()->subYear(),
            ]);
        }

        // file-manager.spec (#6116), its own admin for Fortify's login limit.
        User::factory()->admin()->create([
            'name' => 'Fia Files',
            'email' => 'files-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // software-change.spec (#6553).
        User::factory()->admin()->create([
            'name' => 'Sol Switch',
            'email' => 'switch-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // software-change.spec, starting over (#6571).
        User::factory()->admin()->create([
            'name' => 'Otto Over',
            'email' => 'over-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // mobile-menu, contrast, menu and accessibility.spec (#6737, #6738, #6761, #6758).
        User::factory()->create([
            'name' => 'Shelly Player',
            'email' => 'shell-player@example.com',
            'created_at' => now()->subYear(),
        ]);
        // two-factor-setup, password-hint and menu.spec (#6760, #6759, #6761).
        foreach (['setup', 'password', 'wording'] as $name) {
            User::factory()->create([
                'name' => 'Shelly '.ucfirst($name),
                'email' => "shell-{$name}@example.com",
                'created_at' => now()->subYear(),
            ]);
        }
        foreach (['admin', 'contrast-light', 'contrast-dark', 'menu', 'axe', 'focus', 'touch'] as $name) {
            User::factory()->admin()->create([
                'name' => 'Shelly '.ucfirst($name),
                'email' => "shell-{$name}@example.com",
                'created_at' => now()->subYear(),
            ]);
        }

        // alerts.spec (#6545).
        User::factory()->admin()->create([
            'name' => 'Ada Alert',
            'email' => 'alerts-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // file-conflicts.spec (#6753): two admins with the same file open.
        User::factory()->admin()->create([
            'name' => 'Dee Desk',
            'email' => 'desk-admin@example.com',
            'created_at' => now()->subYear(),
        ]);
        User::factory()->admin()->create([
            'name' => 'Bea Bureau',
            'email' => 'bureau-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // file-browse.spec (#6765).
        User::factory()->admin()->create([
            'name' => 'Shea Shelf',
            'email' => 'shelf-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // unsaved-work.spec (#6736).
        User::factory()->admin()->create([
            'name' => 'Wes Warned',
            'email' => 'unsaved-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // world-switch.spec (#6731).
        User::factory()->admin()->create([
            'name' => 'Wes Worlds',
            'email' => 'worlds-admin@example.com',
            'created_at' => now()->subYear(),
        ]);

        // server-form.spec (#6732, #6748, #6750, #6762), a-first-visit.spec and servers.spec's EULA and
        // list tests (#6749, #6739): one admin per test, for Fortify's login limit.
        foreach (['errors', 'create', 'choices', 'first', 'eula', 'lists'] as $name) {
            User::factory()->admin()->create([
                'name' => 'Finn '.ucfirst($name),
                'email' => "form-{$name}-admin@example.com",
                'created_at' => now()->subYear(),
            ]);
        }

        // status.spec (#6733, #6734): one admin per test, for the limits on logins and starts.
        foreach (['checks', 'start', 'stop', 'words', 'share', 'wait', 'notice', 'layout'] as $name) {
            User::factory()->admin()->create([
                'name' => 'Stat '.ucfirst($name),
                'email' => "status-{$name}-admin@example.com",
                'created_at' => now()->subYear(),
            ]);
        }

        // pack-update.spec (#7095): one admin per test, for the limits on logins and starts.
        foreach (['url', 'modrinth'] as $name) {
            User::factory()->admin()->create([
                'name' => 'Paz '.ucfirst($name),
                'email' => "pack-{$name}-admin@example.com",
                'created_at' => now()->subYear(),
            ]);
        }

        // account-hardening.spec (#7179): the mail with this link was "sent" already.
        $change = new EmailChange;
        $change->user_id = User::factory()->create([
            'name' => 'Mona Mover',
            'email' => 'mover@example.com',
            'created_at' => now()->subYear(),
        ])->id;
        $change->email = 'moved@example.com';
        $change->token_hash = hash('sha256', str_repeat('e2e0', 10));
        $change->expires_at = now()->addDay();
        $change->save();

        // account-hardening.spec (#7184): logs out and presses Back.
        User::factory()->create([
            'name' => 'Lee Leaver',
            'email' => 'leaver@example.com',
            'created_at' => now()->subYear(),
        ]);
    }

    /** Base32; tests/e2e/two-factor.spec.ts makes the codes from them. */
    public const TOTP_SECRETS = [
        'two-factor-typed@example.com' => 'JBSWY3DPEHPK3PXP',
        'two-factor-pasted@example.com' => 'KRSXG5CTMVRXEZLU',
        'two-factor-named@example.com' => 'GEZDGNBVGY3TQOJQ',
    ];
}
