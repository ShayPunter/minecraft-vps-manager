<?php

namespace App\Console\Commands;

use App\WorldStorage\DeletedWorlds;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Scheduled hourly (#6559).
 */
#[Signature('worlds:purge-deleted')]
#[Description('Remove the kept worlds of deleted servers whose time is up')]
class PurgeDeletedWorlds extends Command
{
    public function handle(DeletedWorlds $worlds): int
    {
        $this->info("Removed {$worlds->purge()} world(s) of deleted servers.");

        return self::SUCCESS;
    }
}
