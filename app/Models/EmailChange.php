<?php

namespace App\Models;

use App\Notifications\ConfirmNewEmail;
use App\Notifications\EmailChangeRequested;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

use function Illuminate\Support\defer;

/**
 * A new email address that waits for its owner to open the link sent there (#7179). Until then
 * the account keeps the old one. Only a hash of the token is stored. A change of the password or
 * the address made in another way removes it (User::booted()).
 *
 * @property int $id
 * @property int $user_id
 * @property string $email
 * @property string $token_hash
 * @property CarbonImmutable $expires_at
 * @property User $user
 */
class EmailChange extends Model
{
    public const HOURS = 24;

    /** The route refuses anything else early. */
    public const TOKEN_PATTERN = '[A-Za-z0-9]{40}';

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    /**
     * Sends the link to the new address and a notice to the old one.
     */
    public static function request(User $user, string $email): void
    {
        $token = Str::random(40);

        DB::transaction(function () use ($user, $email, $token): void {
            self::query()->where('user_id', $user->id)->delete();

            $change = new self;
            $change->user_id = $user->id;
            $change->email = $email;
            $change->token_hash = self::hash($token);
            $change->expires_at = CarbonImmutable::now()->addHours(self::HOURS);
            $change->save();
        });

        $url = route('email-change.confirm', $token);

        // Apart, so that one address that refuses mail doesn't stop the other.
        defer(fn () => $user->notify(new EmailChangeRequested))->always();
        defer(fn () => Notification::route('mail', $email)->notify(new ConfirmNewEmail($url)))->always();
    }

    /**
     * The change this link confirms, for this account only, or null: unknown, used, replaced,
     * expired or somebody else's.
     */
    public static function findUsable(User $user, string $token): ?self
    {
        return self::query()
            ->where('user_id', $user->id)
            ->where('token_hash', self::hash($token))
            ->where('expires_at', '>', now())
            ->first();
    }

    /**
     * The account gets the new address. False when another request was first, or when another
     * account got the address in the meantime.
     */
    public function confirm(): bool
    {
        try {
            return DB::transaction(function (): bool {
                if (self::query()->whereKey($this->id)->where('expires_at', '>', now())->delete() !== 1) {
                    return false;
                }

                $user = $this->user;
                $user->email = $this->email;
                $user->email_verified_at = CarbonImmutable::now();
                $user->save();

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }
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
