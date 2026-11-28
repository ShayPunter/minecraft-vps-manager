<?php

namespace App\WorldStorage\Links;

/**
 * An open download (#6094): the body as a readable stream, and its length when the server
 * said (Content-Length).
 */
final readonly class LinkDownload
{
    /**
     * @param  resource  $stream
     */
    public function __construct(
        public mixed $stream,
        public ?int $length,
    ) {}
}
