<?php

namespace App\WorldStorage\Links;

/**
 * Opens a download link for a link import (#6094) as a stream, so the zip can go straight
 * into world storage without landing on the app server's disk.
 */
interface LinkFetcher
{
    /**
     * @throws LinkRefused with a message for the admin
     */
    public function open(string $url): LinkDownload;
}
