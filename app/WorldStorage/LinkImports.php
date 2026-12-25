<?php

namespace App\WorldStorage;

use App\Jobs\ImportWorldFromLink;
use App\Models\Server;
use App\Models\User;
use App\WorldStorage\Links\CountingFilter;
use App\WorldStorage\Links\LinkDownload;
use App\WorldStorage\Links\LinkFetcher;
use App\WorldStorage\Links\LinkProgress;
use App\WorldStorage\Links\LinkRefused;
use App\WorldStorage\Links\PrefixedStream;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Import a world from a download link (#6094): a pre-signed S3 link, an old host's backup
 * link, a direct Dropbox/Drive link. A queued job (ImportWorldFromLink) streams the body
 * straight into world storage, so it never goes through the browser, Cloudflare or the app
 * server's disk. The link is only in the (encrypted) job and never stored or logged in
 * full, since pre-signed links carry a signature. Like an import from the storage folder
 * (#6092), the zip is checked by the server's next start.
 *
 * Progress per server is kept in the cache: queued → downloading → done | failed.
 */
class LinkImports
{
    private const KEY = 'mvm:link-import:';

    /** A download that hasn't reported for this long has died with its worker. */
    private const STALE_SECONDS = 600;

    public function __construct(
        private readonly WorldStorage $storage,
        private readonly Archives $archives,
        private readonly LinkFetcher $fetcher,
        private readonly Repository $cache,
    ) {}

    public function maxBytes(): int
    {
        return (int) config('world_storage.link_max_gb') * 1024 ** 3;
    }

    /**
     * Queue an import. Refused when the link is no good on its face, storage isn't set up,
     * the server runs or another import for it is still going.
     *
     * @throws StorageUnavailable
     * @throws RuntimeException with a message for the admin
     */
    public function start(Server $server, User $by, string $url): void
    {
        $this->storage->settings();
        $host = parse_url($url, PHP_URL_HOST);

        if (! str_starts_with(strtolower($url), 'https://') || ! is_string($host) || $host === '') {
            throw new RuntimeException('Give a full https:// link.');
        }

        if ($server->activeRun()->exists()) {
            throw new RuntimeException("Stop {$server->name} first: its stop would save over the import.");
        }

        if (in_array($this->status($server)['state'] ?? null, ['queued', 'downloading'], true)) {
            throw new RuntimeException('An import from a link is already going for this server.');
        }

        $this->put($server, ['state' => 'queued', 'host' => strtolower($host), 'bytes' => 0, 'total' => null, 'error' => null, 'file_name' => null]);
        Log::info('World import from a link queued', ['server' => $server->slug, 'host' => strtolower($host), 'by' => $by->id]);

        ImportWorldFromLink::dispatch($server->id, $by->id, $url);
    }

    /**
     * @return array{state: string, host: string, bytes: int, total: int|null, error: string|null, file_name: string|null, updated_at: int}|null
     */
    public function status(Server $server): ?array
    {
        /** @var array{state: string, host: string, bytes: int, total: int|null, error: string|null, file_name: string|null, updated_at: int}|null $status */
        $status = $this->cache->get(self::KEY.$server->id);

        if (is_array($status) && $status['state'] === 'downloading' && time() - $status['updated_at'] > self::STALE_SECONDS) {
            $status = [...$status, 'state' => 'failed', 'error' => 'The download stopped answering (the queue worker may have restarted). Try again.'];
        }

        return is_array($status) ? $status : null;
    }

    /**
     * The job's work: stream the link into world storage and make it the current world.
     */
    public function run(Server $server, User $by, string $url): void
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = null;

        try {
            $settings = $this->storage->settings();

            if ($server->activeRun()->exists()) {
                throw new RuntimeException("Stop {$server->name} first: its stop would save over the import.");
            }

            $download = $this->fetcher->open($url);

            if ($download->length !== null && $download->length > $this->maxBytes()) {
                fclose($download->stream);

                throw new LinkRefused('The download is bigger than the '.config('world_storage.link_max_gb').' GB limit.');
            }

            // The first bytes say zip or tar.gz, which names the stored file (prepare.sh unpacks
            // by its ending); PrefixedStream hands them on to storage with the rest.
            $head = '';

            while (strlen($head) < 4 && ! feof($download->stream)) {
                $chunk = fread($download->stream, 4 - strlen($head));

                if ($chunk === false || $chunk === '') {
                    break;
                }

                $head .= $chunk;
            }

            $format = ArchiveFormat::fromHead($head);

            if ($format === null) {
                fclose($download->stream);

                throw new LinkRefused("That link didn't give a zip or tar.gz file (it may be a web page: use the direct download link).");
            }

            $download = new LinkDownload(PrefixedStream::wrap($download->stream, $head), $download->length);

            $this->put($server, ['state' => 'downloading', 'host' => $host, 'bytes' => 0, 'total' => $download->length, 'error' => null, 'file_name' => null]);

            $progress = new LinkProgress($this->maxBytes(), fn (int $bytes) => $this->put($server, [
                'state' => 'downloading', 'host' => $host, 'bytes' => $bytes, 'total' => $download->length, 'error' => null, 'file_name' => null,
            ]));
            CountingFilter::register();
            stream_filter_append($download->stream, CountingFilter::NAME, STREAM_FILTER_READ, $progress);

            $path = $this->archives->newPath($server, 'link.'.$format);
            $disk = $this->storage->disk($settings);

            try {
                // S3: the SDK's default 5 MB parts would cap an unknown-length stream at
                // ~48 GB (10,000 parts); each part is buffered in php://temp, not memory.
                $disk->writeStream($path, $download->stream, ['part_size' => (int) config('world_storage.s3_part_mb') * 1024 * 1024]);
            } catch (Throwable $e) {
                throw new RuntimeException($progress->error ?? "Saving it to world storage failed: {$e->getMessage()}", previous: $e);
            } finally {
                if (is_resource($download->stream)) {
                    fclose($download->stream);
                }
            }

            if ($progress->error !== null) {
                throw new RuntimeException($progress->error);
            }

            if ($progress->bytes < 4) {
                throw new RuntimeException("That link didn't give a zip or tar.gz file (it may be a web page: use the direct download link).");
            }

            if ($download->length !== null && $progress->bytes !== $download->length) {
                throw new RuntimeException("The download stopped after {$progress->bytes} of {$download->length} bytes.");
            }

            $stored = $disk->size($path);

            if ($stored !== $progress->bytes) {
                throw new RuntimeException("World storage has {$stored} bytes of the {$progress->bytes} downloaded: nothing was changed.");
            }

            $server->refresh();

            if ($server->activeRun()->exists()) {
                throw new RuntimeException("{$server->name} was started during the download, so it wasn't used.");
            }

            $archive = $this->archives->record($server, $path, $stored, null, 'import', null, $by, null);
            $path = null;
            $this->archives->lookForLevel($archive);
            $this->put($server, ['state' => 'done', 'host' => $host, 'bytes' => $stored, 'total' => $stored, 'error' => null, 'file_name' => $archive->fileName()]);
            Log::info('World imported from a link', ['server' => $server->slug, 'host' => $host, 'archive' => $archive->id, 'size' => $stored, 'by' => $by->id]);
        } catch (Throwable $e) {
            $message = $e instanceof LinkRefused || $e instanceof StorageUnavailable || $e instanceof RuntimeException
                ? $e->getMessage()
                : 'The import failed.';
            $this->fail($server, $host, $message);
            Log::info('World import from a link failed', ['server' => $server->slug, 'host' => $host, 'error' => $message]);
        } finally {
            if ($path !== null) {
                $this->deleteQuietly($path);
            }
        }
    }

    public function fail(Server $server, string $host, string $message): void
    {
        $this->put($server, ['state' => 'failed', 'host' => $host, 'bytes' => 0, 'total' => null, 'error' => mb_substr($message, 0, 500), 'file_name' => null]);
    }

    /**
     * @param  array{state: string, host: string, bytes: int, total: int|null, error: string|null, file_name: string|null}  $status
     */
    private function put(Server $server, array $status): void
    {
        $this->cache->put(self::KEY.$server->id, [...$status, 'updated_at' => time()], now()->addDay());
    }

    private function deleteQuietly(string $path): void
    {
        try {
            $disk = $this->storage->disk();

            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        } catch (Throwable $e) {
            Log::warning("Couldn't delete the partial link import {$path}: {$e->getMessage()}");
        }
    }
}
