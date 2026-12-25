<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A one-time link with which someone chooses their own password (#6768). Only a hash of the
 * token is stored, so the link itself is shown once, when an admin makes it. Any change of the
 * password removes the link (User::booted()).
 *
 * @property int $id
 * @property int $user_id
 * @property string $token_hash
 * @property CarbonImmutable $expires_at
 * @property User $user
 */
class PasswordLink extends Model
{
    public const DAYS = 7;

    /** The route refuses anything else early. */
    public const TOKEN_PATTERN = '[A-Za-z0-9]{40}';

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    /**
     * Makes a link for this account and returns its address. An earlier link stops working.
     */
    public static function issue(User $user): string
    {
        $token = Str::random(40);

        DB::transaction(function () use ($user, $token): void {
            self::query()->where('user_id', $user->id)->delete();

            $link = new self;
            $link->user_id = $user->id;
            $link->token_hash = self::hash($token);
            $link->expires_at = CarbonImmutable::now()->addDays(self::DAYS);
            $link->save();
        });

        return route('password-link.show', $token);
    }

    /**
     * The link this token opens, or null: unknown, used, replaced or expired.
     */
    public static function findUsable(string $token): ?self
    {
        return self::query()
            ->with('user')
            ->where('token_hash', self::hash($token))
            ->where('expires_at', '>', now())
            ->first();
    }

    /**
     * Uses the link up. False when another request was first, or it just expired.
     */
    public function consume(): bool
    {
        return self::query()->whereKey($this->id)->where('expires_at', '>', now())->delete() === 1;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
