<?php

namespace App\WorldStorage\Links;

use App\WorldStorage\WorldStorage;

/**
 * Stands in for PinnedHttpsFetcher in testing and e2e (#6094): `https://fake-links.invalid/<name>`
 * serves the file `.fake-links/<name>` from the fake world storage folder, so a test (or an
 * E2E spec) drops a file there and imports it by link. Any other link is refused the way a
 * real one would be: a missing file answers 404, `nolength-` files send no Content-Length.
 */
class FakeLinkFetcher implements LinkFetcher
{
    public const HOST = 'fake-links.invalid';

    public const FOLDER = '.fake-links';

    public function __construct(private readonly WorldStorage $storage) {}

    public function open(string $url): LinkDownload
    {
        $parts = parse_url($url);

        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])) {
            throw new LinkRefused('Give a full https:// link.');
        }

        if ($parts['host'] !== self::HOST) {
            throw new LinkRefused("Couldn't find {$parts['host']}.");
        }

        $name = basename((string) ($parts['path'] ?? ''));
        $disk = $this->storage->disk();
        $path = self::FOLDER.'/'.$name;

        if ($name === '' || ! $disk->exists($path)) {
            throw new LinkRefused('The link answered HTTP 404.');
        }

        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {
            throw new LinkRefused('The link answered HTTP 500.');
        }

        return new LinkDownload($stream, str_starts_with($name, 'nolength-') ? null : $disk->size($path));
    }
}
