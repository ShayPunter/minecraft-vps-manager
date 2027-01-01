<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\User;
use App\Servers\Alerter;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;

use function Illuminate\Support\defer;

/**
 * Who logged in from where, and which admin did what (#7207): storage/logs/security-<day>.log,
 * kept 14 days since it holds IP addresses. Accounts and servers are numbers in it. Never write a
 * name, an email address, a password or a link to it, and no typed login either: people type
 * their password into the wrong field.
 */
class SecurityLog
{
    /** Wrong tries within an hour that send an alert, once an hour. */
    public const FAILED_PER_ACCOUNT = 10;

    public const FAILED_ON_THE_SITE = 50;

    public static function register(): void
    {
        Event::listen(fn (Login $event) => self::write('login', self::account($event->user)));
        Event::listen(fn (Logout $event) => self::write('logout', self::account($event->user)));
        Event::listen(function (Failed $event): void {
            self::write('login.failed', self::account($event->user));
            self::countFailure($event->user);
        });
        Event::listen(function (TwoFactorAuthenticationFailed $event): void {
            self::write('login.two-factor-failed', self::account($event->user));
            self::countFailure($event->user);
        });
        Event::listen(fn (PasswordReset $event) => self::write('password.reset-by-email', self::account($event->user)));
        Event::listen(fn (TwoFactorAuthenticationConfirmed $event) => self::write('two-factor.on', self::account($event->user)));
        Event::listen(fn (TwoFactorAuthenticationDisabled $event) => self::write('two-factor.off', self::account($event->user)));
        Event::listen(fn (RecoveryCodesGenerated $event) => self::write('two-factor.new-recovery-codes', self::account($event->user)));
        Event::listen(fn (RecoveryCodeReplaced $event) => self::write('two-factor.recovery-code-used', self::account($event->user)));
    }

    /**
     * `by` is the account that is logged in, null for a guest or a command on the server.
     *
     * @param  array<string, bool|int|string|list<string>|null>  $context
     */
    public static function write(string $event, array $context = []): void
    {
        Log::channel('security')->info($event, [
            'by' => auth()->id(),
            ...$context,
            'ip' => app()->runningInConsole() && ! app()->runningUnitTests() ? null : request()->ip(),
        ]);
    }

    /**
     * An account was made an admin, in whichever way.
     */
    public static function newAdmin(User $user): void
    {
        app(Alerter::class)->send('A new admin', 'An account got the admin role: '.route('admin.users.edit', $user).'. If that is not right, take the role away and check the other admins.');
    }

    public static function becameAdmin(?Role $before, User $user): bool
    {
        return $before !== Role::Admin && $user->role === Role::Admin;
    }

    /**
     * @return array<string, int|null>
     */
    private static function account(mixed $user): array
    {
        return ['account' => $user instanceof User ? $user->id : null];
    }

    /**
     * The alerts go out after the answer, so that a slow mail server tells nobody that an
     * address has an account (#7182).
     */
    private static function countFailure(mixed $user): void
    {
        if ($user instanceof User && RateLimiter::hit("failed-logins:account:{$user->id}", 3600) === self::FAILED_PER_ACCOUNT) {
            $url = route('admin.users.edit', $user);
            defer(fn () => app(Alerter::class)->send('Many failed logins for one account', self::FAILED_PER_ACCOUNT." wrong tries within an hour for {$url}. If its owner didn't do that, somebody may be guessing the password."))->always();
        }

        if (RateLimiter::hit('failed-logins:site', 3600) === self::FAILED_ON_THE_SITE) {
            defer(fn () => app(Alerter::class)->send('Many failed logins', self::FAILED_ON_THE_SITE.' wrong tries within an hour on the whole site. Somebody may be guessing passwords. storage/logs/security-*.log has the IP addresses.'))->always();
        }
    }
}
