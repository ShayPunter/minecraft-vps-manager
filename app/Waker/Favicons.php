<?php

namespace App\Waker;

use App\Models\Server;
use App\WorldStorage\Links\LinkDownload;
use App\WorldStorage\Links\LinkFetcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Server icons for the waker's server-list entry (#5620). The game wants a 64×64 PNG as a data
 * URI. The sweep fetches each wake-on-join server's `icon_url` (an admin's https link) and
 * caches the resized PNG; the waker only ever reads the cache, so a slow image host never
 * holds up a ping. Needs GD (Forge's PHP has it); without it there's simply no icon.
 *
 * Fetched like a world import's link (PinnedHttpsFetcher): public addresses only, redirects
 * checked too (#7211). Read up to the size limit, and its dimensions are checked before GD
 * unpacks it.
 */
class Favicons
{
    private const TTL_SECONDS = 86_400;

    /** A failed fetch is tried again after this long. */
    private const RETRY_SECONDS = 3_600;

    private const MAX_IMAGE_BYTES = 2 * 1024 * 1024;

    /** Per side: GD needs 4 bytes a pixel, so 2048 × 2048 is 16 MB. */
    private const MAX_SIDE = 2048;

    /** For the whole picture, however slowly it comes in. */
    private const MAX_SECONDS = 20;

    public function __construct(private readonly LinkFetcher $links) {}

    public function get(Server $server): ?string
    {
        $cached = Cache::get(self::key($server));

        return is_array($cached) && ($cached['url'] ?? null) === $server->icon_url && is_string($cached['data'] ?? null)
            ? $cached['data']
            : null;
    }

    /**
     * Fetch and resize the icon unless the cache already has this URL (or a recent failure).
     */
    public function warm(Server $server): void
    {
        $url = $server->icon_url;

        if ($url === null) {
            Cache::forget(self::key($server));

            return;
        }

        $cached = Cache::get(self::key($server));

        if (is_array($cached) && ($cached['url'] ?? null) === $url) {
            return;
        }

        // Noted as failed first: a picture that ends this process isn't tried again every sweep.
        Cache::put(self::key($server), ['url' => $url, 'data' => null], self::RETRY_SECONDS);
        $data = $this->fetch($url);

        if ($data !== null) {
            Cache::put(self::key($server), ['url' => $url, 'data' => $data], self::TTL_SECONDS);
        }
    }

    public static function supported(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagepng');
    }

    private function fetch(string $url): ?string
    {
        if (! self::supported() || ! str_starts_with($url, 'https://')) {
            return null;
        }

        try {
            $body = self::read($this->links->open($url));
        } catch (Throwable $e) {
            Log::info("Waker icon not fetched from {$url}: {$e->getMessage()}");

            return null;
        }

        return self::toFavicon($body);
    }

    private static function read(LinkDownload $download): string
    {
        try {
            if ($download->length !== null && $download->length > self::MAX_IMAGE_BYTES) {
                throw new RuntimeException('the picture is over 2 MB.');
            }

            $body = '';
            $deadline = microtime(true) + self::MAX_SECONDS;

            while (! feof($download->stream)) {
                $piece = fread($download->stream, 65_536);

                if ($piece === false || stream_get_meta_data($download->stream)['timed_out'] || microtime(true) > $deadline) {
                    throw new RuntimeException('it took too long.');
                }

                $body .= $piece;

                if (strlen($body) > self::MAX_IMAGE_BYTES) {
                    throw new RuntimeException('the picture is over 2 MB.');
                }
            }

            return $body;
        } finally {
            fclose($download->stream);
        }
    }

    /**
     * Any image GD reads → a 64×64 PNG data URI, the picture fitted inside and centred on a
     * transparent square.
     */
    public static function toFavicon(string $image): ?string
    {
        if (! self::supported()) {
            return null;
        }

        // Read from the header, before GD unpacks anything.
        $size = @getimagesizefromstring($image);

        if ($size === false || $size[0] < 1 || $size[1] < 1 || $size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE) {
            return null;
        }

        $source = @imagecreatefromstring($image);

        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = 64 / max($width, $height, 1);
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));

        $icon = imagecreatetruecolor(64, 64);
        imagealphablending($icon, false);
        imagesavealpha($icon, true);
        imagefill($icon, 0, 0, (int) imagecolorallocatealpha($icon, 0, 0, 0, 127));
        imagealphablending($icon, true);
        imagecopyresampled($icon, $source, intdiv(64 - $w, 2), intdiv(64 - $h, 2), 0, 0, $w, $h, $width, $height);

        ob_start();
        imagepng($icon);
        $png = (string) ob_get_clean();

        return 'data:image/png;base64,'.base64_encode($png);
    }

    private static function key(Server $server): string
    {
        return "mvm:waker:favicon:{$server->id}";
    }
}
