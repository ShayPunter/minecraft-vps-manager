<?php

namespace App\WorldStorage\Links;

use App\WorldStorage\ArchiveFormat;
use php_user_filter;

/**
 * A read filter on a link import's download (#6094): counts the bytes as world storage reads
 * them, stops the read once the size cap is passed, and stops it at once when the file
 * doesn't start like a zip or tar.gz (a sharing site's web page instead of the file). The reason is
 * left in the LinkProgress it was given, since the reader only sees the read fail.
 *
 * @property LinkProgress $params
 */
class CountingFilter extends php_user_filter
{
    public const NAME = 'mvm.link-count';

    public static function register(): void
    {
        if (! in_array(self::NAME, stream_get_filters(), true)) {
            stream_filter_register(self::NAME, self::class);
        }
    }

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        $progress = $this->params;

        while ($bucket = stream_bucket_make_writeable($in)) {
            if (strlen($progress->head) < 4) {
                $progress->head .= substr($bucket->data, 0, 4 - strlen($progress->head));

                if (strlen($progress->head) === 4 && ArchiveFormat::fromHead($progress->head) === null) {
                    $progress->error = "That link didn't give a zip or tar.gz file (it may be a web page: use the direct download link).";

                    return PSFS_ERR_FATAL;
                }
            }

            $progress->bytes += $bucket->datalen;

            if ($progress->bytes > $progress->maxBytes) {
                $progress->error = 'The download is bigger than the '.intdiv($progress->maxBytes, 1024 ** 3).' GB limit.';

                return PSFS_ERR_FATAL;
            }

            $consumed += $bucket->datalen;
            stream_bucket_append($out, $bucket);
        }

        $progress->tick();

        return PSFS_PASS_ON;
    }
}
