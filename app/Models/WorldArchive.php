<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One archive of a server's folder on the world storage server (#5288). Only
 * App\WorldStorage\Archives writes these, so nothing is mass assigned.
 *
 * @property int $id
 * @property int $server_id
 * @property string $path relative to the storage server's base folder
 * @property int $size bytes
 * @property string|null $sha256 null for an import (#6092) until its first start has checked it
 * @property string $source upload, save or import
 * @property int|null $server_run_id the run whose stop saved it
 * @property int|null $uploaded_by
 * @property array<string, string>|null $files its server.properties, run.sh etc. as saved (#5377, ServerFiles); null before #5377
 * @property CarbonImmutable|null $pinned_at kept as the world from before a version update (#6115), never pruned while set
 * @property string|null $pinned_for the version that update went to
 * @property string|null $software what it ran when it was pinned, with the next three: what a rollback restores
 * @property string|null $minecraft_version
 * @property int|null $minecraft_build
 * @property int|null $java_version
 * @property array<string, mixed>|null $settings the software settings that go with this world (Server attributes, SOFTWARE_SETTINGS), "label" and "reason": "save", "replaced" (#6731), "update" with "edited_files" for the world from before a modpack update (#7095), or none for a start over (#6571)
 * @property bool|null $has_level whether an upload or import holds a level.dat (#6731); null = not known
 * @property string|null $world_version the version its level.dat names (#6553), null = not known
 * @property CarbonImmutable|null $version_checked_at when that was looked at (WorldVersion)
 * @property list<array{name: string, sha512: string}>|null $mods a Fabric server's mods/*.jar as saved (#6115); null = not listed
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Server $server
 * @property-read User|null $uploader
 */
class WorldArchive extends Model
{
    /** Server attributes that belong to the files in its folder: set aside and put back with them. */
    public const SOFTWARE_SETTINGS = ['software', 'minecraft_version', 'minecraft_build', 'java_version', 'start_command', 'heap_mb', 'pack_url', 'pack_sha256', 'modrinth_project_id', 'modrinth_version_id', 'modrinth_title', 'run_sh', 'user_jvm_args'];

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
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function fileName(): string
    {
        return basename($this->path);
    }

    /**
     * Whether the app knows the zip's SHA-256 and has seen it pass the zip rules. An import
     * (#6092) is only checked by its first start, on the VPS.
     */
    public function isChecked(): bool
    {
        return $this->sha256 !== null;
    }

    /**
     * Keep it as the world from before an update (#6115), with what a rollback puts back.
     */
    public function pin(Server $server, string $version): void
    {
        $this->settings = null;
        $this->pinned_at = now();
        $this->pinned_for = $version;
        $this->software = $server->software->value;
        $this->minecraft_version = $server->minecraft_version;
        $this->minecraft_build = $server->minecraft_build;
        $this->java_version = $server->java_version;
        $this->save();
    }

    /**
     * Keep it as the world from before a modpack update (#7095). The pack is the one its own stop
     * noted, the rest is what the server has now.
     *
     * @param  list<string>  $editedFiles  what the new pack replaces of the admins' changes
     */
    public function pinBeforePack(Server $server, string $version, string $from, array $editedFiles): void
    {
        $noted = ($this->settings['software'] ?? null) === $server->software->value
            ? array_intersect_key((array) $this->settings, array_flip(['pack_url', 'pack_sha256', 'modrinth_project_id', 'modrinth_version_id', 'modrinth_title', 'minecraft_version']))
            : [];

        $this->noteSoftware($server, 'update');
        $this->settings = [...(array) $this->settings, ...$noted, 'label' => $from, 'edited_files' => $editedFiles];
        $this->pinned_at = now();
        $this->pinned_for = $version;
        $this->save();
    }

    /**
     * What the server runs with this world (#6731), so switching back to it brings that along.
     * Doesn't save.
     */
    public function noteSoftware(Server $server, string $reason): void
    {
        $this->settings = [
            ...array_intersect_key($server->getAttributes(), array_flip(self::SOFTWARE_SETTINGS)),
            'label' => $server->softwareLabel(),
            'reason' => $reason,
        ];
    }

    /**
     * Another world takes its place as the current one (#6731): kept until the server is deleted.
     * What its stop noted stays: the form may have been changed for the next world since.
     *
     * @param  Server  $server  as the database has it now
     */
    public function keepReplaced(Server $server): void
    {
        if (($this->settings['reason'] ?? null) === 'save') {
            $this->settings = [...$this->settings, 'reason' => 'replaced'];
        } else {
            $this->noteSoftware($server, 'replaced');
        }

        $this->pinned_at = now();
        $this->pinned_for = null;
        $this->save();
    }

    /** Set aside when the server started over (#6571). */
    public function isBeforeStartOver(): bool
    {
        return $this->pinned_at !== null && $this->settings !== null && ! isset($this->settings['reason']);
    }

    /** Kept as the way back from a modpack update (#7095). */
    public function isBeforePackUpdate(): bool
    {
        return $this->pinned_at !== null && ($this->settings['reason'] ?? null) === 'update';
    }

    /** Set aside when an upload, an import or a switch put another world in its place (#6731). */
    public function wasReplaced(): bool
    {
        return $this->pinned_at !== null && ($this->settings['reason'] ?? null) === 'replaced';
    }

    /**
     * A normal archive again. What a stop noted stays with it (#6731).
     */
    public function unpin(): void
    {
        $this->pinned_at = null;
        $this->pinned_for = null;
        $this->settings = $this->settings !== null ? [...$this->settings, 'reason' => 'save'] : null;
        $this->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'server_run_id' => 'integer',
            'files' => 'array',
            'mods' => 'array',
            'settings' => 'array',
            'has_level' => 'boolean',
            'pinned_at' => 'datetime',
            'version_checked_at' => 'datetime',
            'minecraft_build' => 'integer',
            'java_version' => 'integer',
        ];
    }
}
