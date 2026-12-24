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
 * @property array<string, mixed>|null $settings set when the server started over (#6571): the software settings that go with this world (Server attributes), and "label"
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
        $this->pinned_at = now();
        $this->pinned_for = $version;
        $this->software = $server->software->value;
        $this->minecraft_version = $server->minecraft_version;
        $this->minecraft_build = $server->minecraft_build;
        $this->java_version = $server->java_version;
        $this->save();
    }

    public function unpin(): void
    {
        $this->pinned_at = null;
        $this->pinned_for = null;
        $this->settings = null;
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
            'pinned_at' => 'datetime',
            'version_checked_at' => 'datetime',
            'minecraft_build' => 'integer',
            'java_version' => 'integer',
        ];
    }
}
