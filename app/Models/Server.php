<?php

namespace App\Models;

use App\Enums\FileAction;
use App\Enums\RunStatus;
use App\Enums\Visibility;
use App\Minecraft\Software;
use Carbon\CarbonImmutable;
use Database\Factories\ServerFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * A Minecraft server's definition. Its VPS exists only while a run is active.
 *
 * @property int $id
 * @property string $name
 * @property string $slug lowercase letters, digits and dashes (names the VPS and the systemd unit)
 * @property string|null $description
 * @property Visibility $visibility public (home page, guests start it), private (signed in) or link only (#5462)
 * @property string|null $share_token a link-only server's share token (encrypted; Admin shows the link)
 * @property string|null $share_token_hash its SHA-256, for the lookup
 * @property string|null $icon_url
 * @property string $server_type
 * @property string $location
 * @property string $start_command
 * @property int $java_version
 * @property Software $software custom, or what the first start without a saved world installs (#5351)
 * @property string|null $minecraft_version the version it installs (null for custom and pack URLs)
 * @property int|null $minecraft_build the Paper build it runs, null when unknown (#6115)
 * @property string|null $updating_to the version the next start updates it to (#6115, VersionUpdates)
 * @property Software|null $updating_software the software that start changes it to, null = stays the same (#6553)
 * @property int|null $update_java_version the Java that version needs
 * @property array{label: string, from: string, java_version: int, pack_url?: string, pack_sha256?: string|null, modrinth_version_id?: string, minecraft_version?: string}|null $updating_pack the modpack version the next start updates it to (#7095, PackUpdates)
 * @property list<string>|null $edited_files what admins changed in its folder with the file manager (#7095)
 * @property string|null $pack_url a server-pack zip (#5352)
 * @property string|null $pack_sha256 what that zip must be, when the admin gave it (#7193)
 * @property string|null $modrinth_project_id a Modrinth modpack (#5352)
 * @property string|null $modrinth_version_id its version
 * @property string|null $modrinth_title shown in the form
 * @property int|null $heap_mb a modpack's -Xms/-Xmx, from the server type's RAM
 * @property array<string, string>|null $properties server.properties values an admin changed (#5377)
 * @property list<array{uuid: string, name: string}>|null $whitelist written as whitelist.json when set
 * @property list<array{uuid: string, name: string, level: int}>|null $ops written as ops.json when set
 * @property string|null $run_sh written over the pack's run.sh when set
 * @property string|null $user_jvm_args written over the pack's user_jvm_args.txt when set
 * @property int $idle_minutes minutes with nobody on before the watchdog stops it
 * @property list<string>|null $fallback_locations where to try, in order, when its own location has no room for the type (Shay, Nov 29)
 * @property int|null $boot_timeout_minutes minutes a start may take before it's given up, null = the defaults (bootTimeoutMinutes())
 * @property int|null $max_uptime_hours hours online after which the watchdog stops it, also with players on (#7837); null = no limit
 * @property string|null $extra_ports ports the VPS's firewall opens next to Minecraft's, "24454/udp, 8123" (#7212)
 * @property int|null $current_world_archive_id the archive the next start downloads (#5288)
 * @property string|null $subdomain its name inside the DNS zone, e.g. "atm9" → atm9.<domain> (#5338)
 * @property bool $wake_on_join while stopped, its name points at the waker and a join starts it (#5620)
 * @property CarbonImmutable|null $eula_accepted_at when an admin accepted the Minecraft EULA for it (#5367)
 * @property int|null $eula_accepted_by who did
 * @property-read User|null $eulaAcceptor
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ServerRun|null $activeRun
 * @property-read ServerRun|null $latestRun
 * @property-read WorldArchive|null $currentWorldArchive
 */
#[Fillable(['name', 'slug', 'description', 'visibility', 'icon_url', 'server_type', 'location', 'fallback_locations', 'start_command', 'java_version', 'idle_minutes', 'boot_timeout_minutes', 'max_uptime_hours', 'extra_ports', 'subdomain', 'wake_on_join', 'software', 'minecraft_version', 'pack_url', 'pack_sha256', 'modrinth_project_id', 'modrinth_version_id', 'modrinth_title', 'heap_mb', 'properties', 'whitelist', 'ops', 'run_sh', 'user_jvm_args'])]
class Server extends Model
{
    /** @use HasFactory<ServerFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['software' => 'custom', 'visibility' => 'private'];

    /** @var list<string> */
    protected $hidden = ['share_token', 'share_token_hash'];

    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';

    // One or more DNS labels: "atm9", "mc.atm9" (#5338).
    /** A GB as people read file sizes (worldMinutes()). */
    public const GB = 1_000_000_000;

    public const SUBDOMAIN_PATTERN = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    /**
     * @return HasMany<ServerRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(ServerRun::class);
    }

    /**
     * @return HasOne<ServerRun, $this>
     */
    public function activeRun(): HasOne
    {
        return $this->hasOne(ServerRun::class, 'active_server_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function eulaAcceptor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'eula_accepted_by');
    }

    /**
     * @return HasOne<ServerRun, $this>
     */
    public function latestRun(): HasOne
    {
        return $this->hasOne(ServerRun::class)->latestOfMany();
    }

    /**
     * @return HasMany<WorldArchive, $this>
     */
    public function worldArchives(): HasMany
    {
        return $this->hasMany(WorldArchive::class);
    }

    /**
     * @return BelongsTo<WorldArchive, $this>
     */
    public function currentWorldArchive(): BelongsTo
    {
        return $this->belongsTo(WorldArchive::class, 'current_world_archive_id');
    }

    public function status(): RunStatus
    {
        return $this->activeRun !== null ? $this->activeRun->status : RunStatus::Stopped;
    }

    /**
     * A link-only server always has a share token, and no other server has one: switching
     * away from Link only kills the link, and switching back makes a new one (#5462).
     */
    protected static function booted(): void
    {
        static::saving(function (Server $server): void {
            if ($server->visibility !== Visibility::Link) {
                $server->share_token = null;
                $server->share_token_hash = null;
            } elseif ($server->share_token_hash === null) {
                $server->fillShareToken();
            }
        });
    }

    /**
     * A new share link; the old one stops working at once. Saves.
     */
    public function regenerateShareToken(): void
    {
        $this->fillShareToken();
        $this->save();
    }

    private function fillShareToken(): void
    {
        $token = Str::random(40);
        // Eloquent decrypts the old value to see whether it changed, which throws once APP_KEY
        // has changed (#6587). Without an old value there is nothing to compare.
        unset($this->original['share_token']);
        $this->share_token = $token;
        $this->share_token_hash = self::hashShareToken($token);
    }

    public static function hashShareToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The link-only server this share token opens, if any.
     */
    public static function findByShareToken(string $token): ?self
    {
        return self::query()
            ->where('visibility', Visibility::Link)
            ->where('share_token_hash', self::hashShareToken($token))
            ->first();
    }

    /**
     * The link Admin shows, or null: not link-only, or saved under another APP_KEY.
     */
    public function shareUrl(): ?string
    {
        if ($this->visibility !== Visibility::Link) {
            return null;
        }

        try {
            // The encrypted cast decrypts on read, and throws when APP_KEY changed since.
            $token = $this->getAttribute('share_token');
        } catch (DecryptException) {
            return null;
        }

        return is_string($token) ? route('share.show', $token) : null;
    }

    /**
     * Where a start tries to make the VPS: its own location first, then each fallback in
     * order (never twice).
     *
     * @return list<string>
     */
    public function locationsToTry(): array
    {
        return array_values(array_unique([$this->location, ...($this->fallback_locations ?? [])]));
    }

    /**
     * How long a start may take before the watchdog gives up: the admin's own setting, else
     * defaultBootTimeoutMinutes().
     *
     * @param  bool  $installsPack  the start puts a new modpack under the saved world (#7095)
     */
    public function bootTimeoutMinutes(bool $installsPack = false): int
    {
        return $this->boot_timeout_minutes ?? $this->defaultBootTimeoutMinutes($installsPack);
    }

    /**
     * The limit when the server sets none: minecraft.boot_timeout_minutes, or
     * minecraft.pack_boot_timeout_minutes for a modpack's first install (no saved world yet,
     * so the pack, its mods and the loader get installed), plus worldMinutes() for the saved
     * world the start downloads and unpacks. Never above minecraft.max_boot_timeout_minutes.
     */
    public function defaultBootTimeoutMinutes(bool $installsPack = false): int
    {
        $minutes = (int) config('minecraft.boot_timeout_minutes');

        if ($installsPack || ($this->software->isPack() && $this->current_world_archive_id === null)) {
            $minutes = max($minutes, (int) config('minecraft.pack_boot_timeout_minutes'));
        }

        return min($minutes + $this->worldMinutes(), (int) config('minecraft.max_boot_timeout_minutes'));
    }

    /**
     * Extra minutes a start gets for the current saved world (Shay, Nov 29: a 17 GB world
     * takes far longer than a 2 GB one): minecraft.world_minutes_per_gb for every started GB.
     */
    public function worldMinutes(): int
    {
        $size = $this->currentWorldArchive->size ?? 0;

        return $size > 0 ? (int) ceil($size / self::GB) * (int) config('minecraft.world_minutes_per_gb') : 0;
    }

    /**
     * How long prepare.sh may run: minecraft.prepare_timeout (pack_prepare_timeout for a pack
     * install) plus worldMinutes(), and at least the server's own "Give up on a start after",
     * so raising that gives the download longer too (the watchdog still ends the start on
     * time). Never above minecraft.max_boot_timeout_minutes, which PrepareServerRun's job
     * timeout is above.
     */
    public function prepareTimeoutSeconds(bool $packInstall): int
    {
        $seconds = (int) config($packInstall ? 'minecraft.pack_prepare_timeout' : 'minecraft.prepare_timeout') + $this->worldMinutes() * 60;

        if ($this->boot_timeout_minutes !== null) {
            $seconds = max($seconds, $this->boot_timeout_minutes * 60);
        }

        return min($seconds, (int) config('minecraft.max_boot_timeout_minutes') * 60);
    }

    /**
     * How long save.sh may run on a stop: minecraft.save_timeout plus worldMinutes() for the
     * world it last saved (zip, upload, read-back and hash each go through all of it; Shay,
     * Nov 29: a 17 GB world can't be saved in 40 minutes), at most minecraft.max_save_minutes,
     * which StopServerRun's job timeout is above. The base leaves room for the world to grow.
     */
    public function saveTimeoutSeconds(): int
    {
        return min(
            (int) config('minecraft.save_timeout') + $this->worldMinutes() * 60,
            (int) config('minecraft.max_save_minutes') * 60,
        );
    }

    /**
     * When the sweep calls a stop that's still "stopping" stuck (its worker died): save.sh's
     * limit plus minecraft.stuck_stop_margin_minutes.
     */
    public function stuckStopMinutes(): int
    {
        return intdiv($this->saveTimeoutSeconds(), 60) + (int) config('minecraft.stuck_stop_margin_minutes');
    }

    /**
     * The version of a Vanilla, Paper or Fabric server whose world a stop has saved: only an
     * update or a rollback changes it (#6115), not the form.
     */
    public function versionIsLocked(): bool
    {
        return $this->minecraft_version !== null
            && in_array($this->software, Software::versioned(), true)
            && $this->currentWorldArchive?->source === 'save';
    }

    /**
     * A modpack server with a saved world: starts use that folder, so another pack in the form
     * would change nothing. Only an update does (#7095), or starting over.
     */
    public function packIsLocked(): bool
    {
        return $this->software->isPack() && $this->current_world_archive_id !== null;
    }

    /** No update waits any more. Doesn't save. */
    public function dropUpdate(): void
    {
        $this->updating_to = null;
        $this->updating_software = null;
        $this->updating_pack = null;
        $this->update_java_version = null;
    }

    /**
     * A first start that can't work (#6749): the app installs the server itself, so no folder
     * brings its own accepted eula.txt, and nobody ticked the box. A custom server and an
     * uploaded or saved world may have one, so those aren't stopped.
     */
    public function needsEula(): bool
    {
        return $this->software->installs()
            && $this->eula_accepted_at === null
            && $this->current_world_archive_id === null
            && ! ServerFileChange::query()
                ->where('server_id', $this->id)
                ->where('path', 'eula.txt')
                ->whereIn('action', [FileAction::Write, FileAction::Upload])
                ->exists();
    }

    /**
     * The queued update as people read it: "26.3", or "Paper 26.3" when the software changes too.
     */
    public function updatingLabel(): ?string
    {
        return $this->updating_to !== null && $this->updating_software !== null
            ? "{$this->updating_software->label()} {$this->updating_to}"
            : $this->updating_to;
    }

    /**
     * What it runs, as people read it: "Paper 26.3", a Modrinth pack's title, "My own start command".
     */
    public function softwareLabel(): string
    {
        return match (true) {
            $this->software === Software::Modrinth && $this->modrinth_title !== null => $this->modrinth_title,
            in_array($this->software, Software::versioned(), true) => trim("{$this->software->label()} {$this->minecraft_version}"),
            default => $this->software->label(),
        };
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'visibility' => Visibility::class,
            'share_token' => 'encrypted',
            'software' => Software::class,
            'updating_software' => Software::class,
            'updating_pack' => 'array',
            'edited_files' => 'array',
            'properties' => 'array',
            'whitelist' => 'array',
            'ops' => 'array',
            'fallback_locations' => 'array',
            'eula_accepted_at' => 'datetime',
            'java_version' => 'integer',
            'idle_minutes' => 'integer',
            'boot_timeout_minutes' => 'integer',
            'max_uptime_hours' => 'integer',
            'wake_on_join' => 'boolean',
            'heap_mb' => 'integer',
            'minecraft_build' => 'integer',
            'update_java_version' => 'integer',
            'current_world_archive_id' => 'integer',
        ];
    }
}
