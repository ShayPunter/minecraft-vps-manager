<?php

namespace App\WorldStorage;

use App\Models\Server;
use App\Models\User;
use App\Models\WorldArchive;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Browser uploads straight to an S3 bucket (#6093), for worlds over Cloudflare's 100 MB
 * request cap. The app starts a multipart upload with its own keys and gives the browser
 * pre-signed UploadPart links only; the browser PUTs the file's parts to the bucket (which
 * needs a CORS rule, see corsRule()) and hands back each part's ETag, and the app completes
 * the upload, checks the size and records the archive. The zip itself never passes through
 * Cloudflare or the Forge box, so like an import (#6092) it is checked by its first start.
 *
 * Pending uploads live in the cache under a random token, for as long as the links last.
 * In the testing and e2e environments the part links point at this app's own fake part
 * endpoint (FakeS3PartController), which keeps the parts on the fake world storage.
 */
class DirectUploads
{
    private const KEY = 'mvm:direct-upload:';

    /** The archive a finished token became, for a browser that never got the answer (#6756). */
    private const DONE_KEY = 'mvm:direct-upload-done:';

    /** Where the fake part endpoint keeps parts, on the fake world storage. */
    public const FAKE_PARTS_FOLDER = '.fake-s3-parts';

    public function __construct(
        private readonly WorldStorage $storage,
        private readonly S3Transfers $s3,
        private readonly Archives $archives,
        private readonly Repository $cache,
    ) {}

    public function available(): bool
    {
        try {
            return $this->storage->settings()->isS3();
        } catch (StorageUnavailable) {
            return false;
        }
    }

    /**
     * Where the browser sends the parts, such as https://worlds.s3.eu-central-1.amazonaws.com.
     * Null without S3 storage, or with settings no link can be made from.
     */
    public function origin(): ?string
    {
        if (! $this->available()) {
            return null;
        }

        try {
            // The links decide it: the bucket is in the host name or in the path. Signing one asks nobody.
            $url = parse_url($this->s3->downloadUrl($this->storage->settings(), 'origin', 60));
        } catch (Throwable) {
            return null;
        }

        return ($url['scheme'] ?? 'https').'://'.($url['host'] ?? '').(isset($url['port']) ? ':'.$url['port'] : '');
    }

    /**
     * The bucket CORS rule the browser needs: PUT from the app's origin, with ETag readable.
     *
     * @return list<array<string, mixed>>
     */
    public static function corsRule(): array
    {
        $url = parse_url((string) config('app.url'));
        $origin = ($url['scheme'] ?? 'https').'://'.($url['host'] ?? 'localhost').(isset($url['port']) ? ':'.$url['port'] : '');

        return [[
            'AllowedOrigins' => [$origin],
            'AllowedMethods' => ['PUT'],
            'AllowedHeaders' => ['*'],
            'ExposeHeaders' => ['ETag'],
            'MaxAgeSeconds' => 3600,
        ]];
    }

    public function maxBytes(): int
    {
        return (int) config('world_storage.s3_max_world_gb') * 1024 ** 3;
    }

    public function partBytes(): int
    {
        return (int) config('world_storage.s3_part_mb') * 1024 * 1024;
    }

    /**
     * Start an upload of a file of $size bytes and sign one link per part.
     *
     * @return array{token: string, part_bytes: int, part_urls: list<string>}
     *
     * @throws StorageUnavailable
     * @throws RuntimeException with a message for the admin
     */
    public function start(Server $server, User $by, string $name, int $size): array
    {
        $settings = $this->storage->settings();

        if (! $settings->isS3()) {
            throw new RuntimeException('Direct uploads need S3 world storage.');
        }

        $format = ArchiveFormat::fromName($name);

        if ($format === null) {
            throw new RuntimeException('Upload a .zip or .tar.gz file.');
        }

        if ($size <= 0) {
            throw new RuntimeException('That file is empty.');
        }

        if ($size > $this->maxBytes()) {
            throw new RuntimeException('That zip is over the '.config('world_storage.s3_max_world_gb').' GB limit.');
        }

        $partBytes = $this->partBytes();
        $parts = (int) ceil($size / $partBytes);
        $path = $this->archives->newPath($server, 'upload.'.$format);

        try {
            $upload = $this->s3->startUpload($settings, $path, $this->hours() * 3600, $partBytes, $parts);
        } catch (Throwable $e) {
            throw new RuntimeException("The bucket wouldn't start the upload: {$e->getMessage()}", previous: $e);
        }

        $token = Str::random(40);
        $urls = $this->storage->isFake() ? $this->fakePartUrls($token, $parts) : $upload->partUrls;

        $this->cache->put(self::KEY.$token, [
            'server_id' => $server->id,
            'user_id' => $by->id,
            'path' => $path,
            'upload_id' => $upload->uploadId,
            'size' => $size,
            'parts' => $parts,
            'part_bytes' => $partBytes,
        ], now()->addHours($this->hours()));

        Log::info('Direct world upload started', ['server' => $server->slug, 'size' => $size, 'parts' => $parts, 'by' => $by->id]);

        return ['token' => $token, 'part_bytes' => $partBytes, 'part_urls' => $urls];
    }

    /**
     * New links for every part of an upload that's still going (#6756): the old ones expire, and a
     * laptop can sleep in the middle. The browser asks now and then, which also keeps its session
     * alive until complete().
     *
     * @return array{part_urls: list<string>}
     *
     * @throws StorageUnavailable
     * @throws RuntimeException with a message for the admin
     */
    public function renew(Server $server, string $token): array
    {
        $pending = $this->pending($token);

        if ($pending === null || $pending['server_id'] !== $server->id) {
            throw new RuntimeException('That upload has expired or was cancelled: start it again.');
        }

        $settings = $this->storage->settings();

        if (! $settings->isS3()) {
            throw new RuntimeException('World storage was changed during the upload: start it again.');
        }

        $this->cache->put(self::KEY.$token, $pending, now()->addHours($this->hours()));

        return ['part_urls' => $this->storage->isFake()
            ? $this->fakePartUrls($token, $pending['parts'])
            : $this->s3->partUrls($settings, $pending['path'], $pending['upload_id'], $this->hours() * 3600, $pending['parts'])];
    }

    private function hours(): int
    {
        return max(1, (int) config('world_storage.direct_upload_hours'));
    }

    /**
     * @return list<string>
     */
    private function fakePartUrls(string $token, int $parts): array
    {
        return array_map(fn (int $n): string => URL::temporarySignedRoute('fake-s3.part', now()->addHours($this->hours()), ['token' => $token, 'part' => $n]), range(1, $parts));
    }

    /**
     * @return array{server_id: int, user_id: int, path: string, upload_id: string, size: int, parts: int, part_bytes: int}|null
     */
    public function pending(string $token): ?array
    {
        $pending = preg_match('/^[A-Za-z0-9]{40}$/D', $token) === 1 ? $this->cache->get(self::KEY.$token) : null;

        /** @var array{server_id: int, user_id: int, path: string, upload_id: string, size: int, parts: int, part_bytes: int}|null */
        return is_array($pending) ? $pending : null;
    }

    /**
     * Finish the upload with the ETags the bucket gave the browser for each part, check the
     * object's size and make it the server's current (unchecked) archive. A browser whose
     * connection dropped before the answer asks again and gets the same archive.
     *
     * @param  array<int, string>  $etags  part number => ETag
     *
     * @throws StorageUnavailable
     * @throws RuntimeException with a message for the admin
     */
    public function complete(Server $server, User $by, string $token, array $etags): WorldArchive
    {
        try {
            // Longer than any bucket takes; waiting stays under Cloudflare's 100 s.
            return Cache::lock('mvm:direct-upload-complete:'.$token, 600)
                ->block(60, fn (): WorldArchive => $this->finished($server, $token) ?? $this->finish($server, $by, $token, $etags));
        } catch (LockTimeoutException) {
            throw new RuntimeException('The bucket is still putting the parts together. Reload this page in a few minutes.');
        }
    }

    /** What an earlier complete() with this token made. */
    public function finished(Server $server, string $token): ?WorldArchive
    {
        $id = preg_match('/^[A-Za-z0-9]{40}$/D', $token) === 1 ? $this->cache->get(self::DONE_KEY.$token) : null;

        return is_int($id) ? $server->worldArchives()->whereKey($id)->first() : null;
    }

    /**
     * @param  array<int, string>  $etags
     *
     * @throws StorageUnavailable
     * @throws RuntimeException
     */
    private function finish(Server $server, User $by, string $token, array $etags): WorldArchive
    {
        $pending = $this->pending($token);

        if ($pending === null || $pending['server_id'] !== $server->id) {
            throw new RuntimeException('That upload has expired or was cancelled: start it again.');
        }

        ksort($etags);

        if (array_keys($etags) !== range(1, $pending['parts'])) {
            throw new RuntimeException('Some parts of the upload are missing: start it again.');
        }

        $settings = $this->storage->settings();
        $this->cache->forget(self::KEY.$token);

        try {
            if ($this->storage->isFake()) {
                $this->completeFake($token, $pending);
            }

            $this->s3->completeUpload($settings, $pending['path'], $pending['upload_id'], $etags);

            $stored = $this->storage->disk($settings)->size($pending['path']);
        } catch (Throwable $e) {
            $this->s3->abort($settings, new S3Upload($pending['path'], $pending['upload_id'], [], $pending['part_bytes'], '', ''));

            throw new RuntimeException("The bucket wouldn't finish the upload: {$e->getMessage()}", previous: $e);
        }

        if ($stored !== $pending['size']) {
            $this->s3->abort($settings, new S3Upload($pending['path'], $pending['upload_id'], [], $pending['part_bytes'], '', ''));

            throw new RuntimeException("The bucket has {$stored} bytes of the {$pending['size']} uploaded: nothing was changed.");
        }

        $archive = $this->archives->record($server, $pending['path'], $stored, null, 'upload', null, $by, null);
        $this->cache->put(self::DONE_KEY.$token, $archive->id, now()->addDay());
        $this->archives->lookForLevel($archive);

        Log::info('Direct world upload finished', ['server' => $server->slug, 'archive' => $archive->id, 'size' => $stored, 'by' => $by->id]);

        return $archive;
    }

    /**
     * Cancelled in the browser: drop the parts already in the bucket.
     */
    public function abort(Server $server, string $token): void
    {
        $pending = $this->pending($token);

        if ($pending === null || $pending['server_id'] !== $server->id) {
            return;
        }

        $this->cache->forget(self::KEY.$token);

        try {
            $settings = $this->storage->settings();
        } catch (StorageUnavailable) {
            return;
        }

        if ($this->storage->isFake()) {
            $this->storage->disk($settings)->deleteDirectory(self::FAKE_PARTS_FOLDER.'/'.$token);
        }

        $problem = $this->s3->abort($settings, new S3Upload($pending['path'], $pending['upload_id'], [], $pending['part_bytes'], '', ''));

        if ($problem !== null) {
            Log::info("Couldn't abort direct upload {$pending['path']}: {$problem}");
        }
    }

    /**
     * The fake part endpoint keeps a part (testing/e2e only) and answers its ETag.
     */
    public function storeFakePart(string $token, int $part, string $bytes): ?string
    {
        $pending = $this->pending($token);

        if (! $this->storage->isFake() || $pending === null || $part < 1 || $part > $pending['parts']) {
            return null;
        }

        $this->storage->disk()->put(self::FAKE_PARTS_FOLDER."/{$token}/{$part}", $bytes);

        return '"'.md5($bytes).'"';
    }

    /**
     * @param  array{server_id: int, user_id: int, path: string, upload_id: string, size: int, parts: int, part_bytes: int}  $pending
     */
    private function completeFake(string $token, array $pending): void
    {
        $disk = $this->storage->disk();
        // Streamed part by part, so a big fake upload never sits in memory whole.
        $joined = fopen('php://temp', 'w+b');

        if ($joined === false) {
            throw new RuntimeException("Couldn't join the parts.");
        }

        try {
            for ($n = 1; $n <= $pending['parts']; $n++) {
                $part = self::FAKE_PARTS_FOLDER."/{$token}/{$n}";
                $in = $disk->exists($part) ? $disk->readStream($part) : null;

                if (! is_resource($in)) {
                    throw new RuntimeException("Part {$n} never arrived.");
                }

                stream_copy_to_stream($in, $joined);
                fclose($in);
            }

            rewind($joined);
            $disk->writeStream($pending['path'], $joined);
        } finally {
            fclose($joined);
        }

        $disk->deleteDirectory(self::FAKE_PARTS_FOLDER.'/'.$token);
    }
}
