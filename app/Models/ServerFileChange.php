<?php

namespace App\Models;

use App\Enums\FileAction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One pending change to a stopped server's files (#6116). Only App\Servers\FileManager writes
 * these, so nothing is mass assigned.
 *
 * @property int $id the order they're applied in
 * @property int $server_id
 * @property FileAction $action
 * @property string $path inside the server folder (FileManager::cleanPath)
 * @property string|null $contents a text file's new contents
 * @property string|null $storage_path an uploaded file, on world storage
 * @property int|null $size
 * @property string|null $sha256
 * @property int|null $world_archive_id the saved world it was made for
 * @property int|null $server_run_id the run whose start last applied it; it's dropped when that run saves
 * @property int|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Server $server
 * @property-read User|null $author
 */
class ServerFileChange extends Model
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
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => FileAction::class,
            'size' => 'integer',
            'world_archive_id' => 'integer',
            'server_run_id' => 'integer',
        ];
    }
}
