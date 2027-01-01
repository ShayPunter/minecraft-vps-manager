<?php

namespace App\Models;

use App\Enums\RunStatus;
use App\Enums\UpdateState;
use App\Minecraft\Software;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One VPS lifetime. Only App\Servers\ServerLauncher changes it, so nothing is mass assigned.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $active_server_id equal to server_id while active, null once ended
 * @property int|null $started_by
 * @property string|null $started_from_ip
 * @property bool $started_by_join the waker started it: someone joined a Wake on join server (#5818)
 * @property RunStatus $status
 * @property int|null $provider_server_id
 * @property string|null $ipv4
 * @property string|null $location where its VPS was made: the server's location, or a fallback when that had no room
 * @property string|null $server_type the type its VPS was made with (#6744); null before that
 * @property string|null $error
 * @property CarbonImmutable|null $checked_at
 * @property CarbonImmutable|null $online_at
 * @property CarbonImmutable|null $ended_at
 * @property int|null $players_online what the last server-list ping said (null: no answer)
 * @property CarbonImmutable|null $last_players_at the last ping that counted a player
 * @property string|null $stop_reason idle, max_uptime (#7837), admin, starter, boot_timeout, crash_loop (#5376), vps_gone (#6539)
 * @property CarbonImmutable|null $long_run_alerted_at
 * @property int|null $max_uptime_alerted_hours the maximum uptime admins were warned about (#7837)
 * @property CarbonImmutable|null $unresponsive_since the first ping in a row with no answer (CrashGuard); null while it answers
 * @property CarbonImmutable|null $restarting_since systemd or the app is bringing Minecraft back during this outage
 * @property CarbonImmutable|null $recovered_at it answered again after a restart: the idle countdown starts over
 * @property string|null $ssh_private_key this run's OpenSSH private key, encrypted with APP_KEY; wiped once the VPS is gone (#5324)
 * @property int|null $provider_ssh_key_id its public half at the provider
 * @property string|null $ssh_host_key the VPS's own host key (`ssh-ed25519 AAAA…`), pinned on every login (#5527); null for older runs
 * @property CarbonImmutable|null $prepare_queued_at PrepareServerRun was queued (#5288); null again to retry
 * @property CarbonImmutable|null $prepared_at the world is in place and Minecraft was started
 * @property int|null $world_archive_id the archive this run started from (null: a new world)
 * @property int|null $saved_world_archive_id the archive this run's stop saved
 * @property string|null $dns_record_id the A record this run made (#5338); null once deleted
 * @property string|null $dns_zone_id the zone that record is in
 * @property string|null $dns_name the name it pointed at the VPS
 * @property string|null $dns_error why the name couldn't be set (the IP still works)
 * @property string|null $log_token_hash SHA-256 of the token this run's log shipper posts with (#5367)
 * @property string|null $update_to the version this run updates the server to (#6115), copied from the server at Start
 * @property Software|null $update_software the software it changes to, null = stays the same (#6553)
 * @property array{label: string, from: string, java_version: int, pack_url?: string, pack_sha256?: string|null, modrinth_version_id?: string, minecraft_version?: string}|null $update_pack the modpack version it changes to (#7095)
 * @property int|null $update_java_version the Java its VPS gets for that
 * @property int|null $install_build the Paper build this run installed
 * @property UpdateState|null $update_state how far that update is
 * @property bool $maintenance "Update now": players can't join, and it stops by itself once updated
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Server $server
 * @property-read User|null $starter
 */
class ServerRun extends Model
{
    /**
     * Never in toArray()/JSON, so no page, log or API answer can carry the key.
     *
     * @var list<string>
     */
    protected $hidden = ['ssh_private_key', 'log_token_hash'];

    /**
     * @return HasMany<ServerRunLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(ServerRunLog::class);
    }

    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /**
     * The update as people read it: "26.3", or "Paper 26.3" when the software changes too (#6553).
     */
    public function updateLabel(): ?string
    {
        return $this->update_to !== null && $this->update_software !== null
            ? "{$this->update_software->label()} {$this->update_to}"
            : $this->update_to;
    }

    /**
     * An update (#6115) that hasn't reached "Done" yet: until then nothing on the VPS may be
     * saved, whatever ends the run.
     */
    public function isUnprovenUpdate(): bool
    {
        return in_array($this->update_state, [UpdateState::Waiting, UpdateState::Installing], true);
    }

    /**
     * Its world loaded: it was online, or an update's first start finished ("Update now" stops
     * without ever being online). Until then there's no played world on the VPS (#6540).
     */
    public function cameUp(): bool
    {
        return $this->online_at !== null || in_array($this->update_state, [UpdateState::Started, UpdateState::Saved], true);
    }

    /**
     * When the watchdog stops this run if nobody is on (#5378): the server's idle minutes
     * after it came online (boot time never counts) or after the last ping that counted a
     * player, whichever is later. Null before it's online. A ping with no answer doesn't
     * move it, so a server that stopped answering still stops on time.
     */
    public function idleStopsAt(int $idleMinutes): ?CarbonImmutable
    {
        if ($this->online_at === null) {
            return null;
        }

        // The latest of: online, the last player seen, back after a crash (CrashGuard).
        $since = $this->online_at;

        foreach ([$this->last_players_at, $this->recovered_at] as $moment) {
            if ($moment !== null && $moment->greaterThan($since)) {
                $since = $moment;
            }
        }

        return $since->addMinutes($idleMinutes);
    }

    /**
     * When the watchdog stops this run whoever is on (#7837): the server's maximum uptime
     * after it came online. Null without a limit, or before it's online.
     */
    public function maxUptimeEndsAt(?int $hours): ?CarbonImmutable
    {
        return $hours === null ? null : $this->online_at?->addHours($hours);
    }

    /**
     * @param  Builder<ServerRun>  $query
     * @return Builder<ServerRun>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNotNull('active_server_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RunStatus::class,
            'started_by_join' => 'boolean',
            'checked_at' => 'datetime',
            'online_at' => 'datetime',
            'ended_at' => 'datetime',
            'players_online' => 'integer',
            'last_players_at' => 'datetime',
            'long_run_alerted_at' => 'datetime',
            'max_uptime_alerted_hours' => 'integer',
            'unresponsive_since' => 'datetime',
            'restarting_since' => 'datetime',
            'recovered_at' => 'datetime',
            'ssh_private_key' => 'encrypted',
            'provider_ssh_key_id' => 'integer',
            'prepare_queued_at' => 'datetime',
            'prepared_at' => 'datetime',
            'world_archive_id' => 'integer',
            'saved_world_archive_id' => 'integer',
            'update_java_version' => 'integer',
            'install_build' => 'integer',
            'update_state' => UpdateState::class,
            'update_software' => Software::class,
            'update_pack' => 'array',
            'maintenance' => 'boolean',
        ];
    }
}
