<?php

namespace App\WorldStorage;

use RuntimeException;

/**
 * An uploaded zip was refused. The message is shown to the admin.
 */
class UnsafeArchive extends RuntimeException
{
    /**
     * Adds an entry's size to what the archive unpacks to so far (#7221).
     *
     * @throws self when that's more than world_storage.unpacked_max_gb, or no real size
     */
    public static function addSize(int $total, int $size, string $archive): int
    {
        $gb = config()->integer('world_storage.unpacked_max_gb');

        // Negative: a size too big for a number here. Subtracted, so the sum can't wrap round.
        if ($size < 0 || $size > $gb * 1024 ** 3 - $total) {
            throw new self("The {$archive} unpacks to more than {$gb} GB.");
        }

        return $total + $size;
    }
}
