<?php

namespace App\Jobs;

use App\Models\Server;
use App\Models\User;
use App\WorldStorage\LinkImports;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Streams a download link into world storage (#6094). One try (a retry would download it all
 * again); a big world can take hours, hence the long timeout (config
 * world_storage.link_import_timeout, below the database queue's retry_after). Encrypted, so
 * the link and its signature aren't readable in the jobs table.
 */
class ImportWorldFromLink implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public function __construct(
        public readonly int $serverId,
        public readonly int $userId,
        public readonly string $url,
    ) {
        $this->timeout = (int) config('world_storage.link_import_timeout');
    }

    public function handle(LinkImports $imports): void
    {
        $server = Server::query()->find($this->serverId);
        $user = User::query()->find($this->userId);

        if ($server !== null && $user !== null) {
            $imports->run($server, $user, $this->url);
        }
    }

    public function failed(?Throwable $e): void
    {
        $server = Server::query()->find($this->serverId);

        if ($server !== null) {
            app(LinkImports::class)->fail($server, strtolower((string) parse_url($this->url, PHP_URL_HOST)), 'The import stopped: it ran past its time limit or the worker stopped.');
        }
    }
}
