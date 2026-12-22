<?php

namespace App\Enums;

/**
 * How far a run's version update is (#6115), in server_runs.update_state. Null on a run that
 * updates nothing.
 */
enum UpdateState: string
{
    /** The run will install it once its VPS is up. A run that never gets a VPS leaves the update queued. */
    case Waiting = 'waiting';
    /** The new version is being put on top of the saved world, or is starting for the first time. */
    case Installing = 'installing';
    /** Minecraft reached "Done" on the new version. Nothing is saved yet. */
    case Started = 'started';
    /** The stop saved the upgraded folder: the server is on the new version now. */
    case Saved = 'saved';
    /** It didn't work, or was stopped half way. The server is still on the old version and world. */
    case Failed = 'failed';
}
