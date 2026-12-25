<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A deleted server's world, still in storage until `delete_after` (#6559), or until an admin
 * deletes it when that's null (#6755). Only
 * App\WorldStorage\DeletedWorlds writes these, so nothing is mass assigned.
 *
 * @property int $id
 * @property string $server_name
 * @property string $server_slug
 * @property string|null $label what it ran with this world: "Paper 26.3"
 * @property array<string, mixed> $server the server's settings, for a restore
 * @property string $path relative to the storage server's base folder; the file never moves
 * @property int $size bytes
 * @property array<string, mixed> $archive the rest of its WorldArchive row
 * @property CarbonImmutable|null $saved_at
 * @property CarbonImmutable|null $delete_after null = kept until an admin deletes it
 * @property CarbonImmutable|null $created_at when the server was deleted
 */
class DeletedWorld extends Model
{
    public function fileName(): string
    {
        return basename($this->path);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'server' => 'array',
            'archive' => 'array',
            'size' => 'integer',
            'saved_at' => 'datetime',
            'delete_after' => 'datetime',
        ];
    }
}
