<?php

namespace App\Models;

use App\Enums\Role;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;

use function Illuminate\Support\defer;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Role $role
 * @property bool $awaiting_password made by an admin, no password chosen yet (#6768)
 * @property CarbonImmutable|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property CarbonImmutable|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, TwoFactorAuthenticatable;

    /**
     * The role is never mass assigned: only the admin pages and app:create-admin set it.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => 'player',
    ];

    /**
     * A new password, wherever it was set (a link, a reset by email, Settings), ends the wait
     * for one and any link that could still change it (#6768). It also stops a change of the
     * email address that still waits for its link, and so does any new address (#7179).
     */
    protected static function booted(): void
    {
        static::updating(function (User $user): void {
            if ($user->isDirty('password')) {
                $user->awaiting_password = false;
            }
        });

        static::updated(function (User $user): void {
            if ($user->wasChanged('password')) {
                $user->passwordLink()->delete();
            }

            if ($user->wasChanged(['password', 'email'])) {
                $user->emailChange()->delete();
            }
        });
    }

    /**
     * After the answer (#7182): only an address with an account has a mail to send, and waiting
     * for the mail server would tell it apart from one without.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        defer(fn () => $this->notify(new ResetPassword($token)))->always();
    }

    /**
     * @return HasOne<PasswordLink, $this>
     */
    public function passwordLink(): HasOne
    {
        return $this->hasOne(PasswordLink::class);
    }

    /**
     * @return HasOne<EmailChange, $this>
     */
    public function emailChange(): HasOne
    {
        return $this->hasOne(EmailChange::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'awaiting_password' => 'boolean',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'two_factor_confirmed_at' => 'datetime',
        ];
    }
}
