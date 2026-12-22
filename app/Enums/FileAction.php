<?php

namespace App\Enums;

/**
 * What a pending change from the file manager does on the next start (#6116).
 */
enum FileAction: string
{
    case Write = 'write';
    case Upload = 'upload';
    case Delete = 'delete';
    case Folder = 'folder';

    /** Whether it leaves a file at its path. */
    public function putsFile(): bool
    {
        return $this === self::Write || $this === self::Upload;
    }
}
