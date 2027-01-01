export type ServerStatus =
    | 'provisioning'
    | 'booting'
    | 'starting'
    | 'online'
    | 'stopping'
    | 'stop_failed'
    | 'stopped'
    | 'failed';

/** A deleted server's world, still in storage (#6559): App\WorldStorage\DeletedWorlds. */
export type DeletedWorld = {
    id: number;
    server_name: string;
    /** What it ran: "Paper 26.3". */
    label: string | null;
    file_name: string;
    size: number;
    saved_at: string | null;
    /** null = kept until an admin deletes it (#6755). */
    delete_after: string | null;
};

/** Who sees a server (#5462): App\Enums\Visibility. */
export type Visibility = 'public' | 'private' | 'link';

/** How a status looks (#6740): on, on its way, needs someone, off. */
export type ServerLook = 'online' | 'moving' | 'attention' | 'off';

/** A server as App\Servers\ServerPresenter shows it. */
export type ServerSummary = {
    id: number;
    name: string;
    slug: string;
    description: string | null;
    icon_url: string | null;
    visibility: Visibility;
    /** What someone needs to have to join (#6735). */
    game: {
        /** "Java Edition · Paper 26.2" */
        label: string;
        /** Minecraft's version, when the app knows it. */
        version: string | null;
        kind: 'custom' | 'vanilla' | 'paper' | 'fabric' | 'pack';
        /** The modpack's name, when the app knows it. */
        pack: string | null;
    };
    /** Only invited players can join; null where the page doesn't say (guests on the home page). */
    whitelist: boolean | null;
    status: ServerStatus;
    status_label: string;
    look: ServerLook;
    /** Players and guests, while it starts (#6741): "Step 2 of 3: setting it up." */
    progress: string | null;
    /** Why and when it stopped, while it's off and nothing went wrong (#6741). */
    last_stop: {
        reason:
            | 'idle'
            | 'max_uptime'
            | 'admin'
            | 'starter'
            | 'update'
            | 'other';
        at: string;
        saved: boolean;
    } | null;
    /** Online, but Minecraft isn't answering: the app is on it (CrashGuard). */
    health: 'not_responding' | 'restarting' | null;
    /** Admins: a link to the live log. */
    can_view_log: boolean;
    address: string | null;
    /** The VPS's IP while online, also when address is its DNS name (#5338). */
    ip_address: string | null;
    /** Admins only: why the DNS name isn't set. */
    dns_error: string | null;
    /** Admins only: the VPS is in a fallback location, because its own had no room. */
    location_note: string | null;
    players_online: number | null;
    idle_minutes: number;
    /** When the watchdog stops it if nobody is on (#5378); null unless online. */
    stops_at: string | null;
    /** Seconds left at the time of the answer (0 = due); null unless online. */
    stops_in_seconds: number | null;
    /** When its maximum uptime ends, whoever is on (#7837); null without one, or unless online. */
    max_uptime_ends_at: string | null;
    /** Median Start → Online of recent starts (#5379); null without history or once online. */
    typical_boot_seconds: number | null;
    /** Seconds since Start while starting, else null. */
    boot_elapsed_seconds: number | null;
    /** Its next or current start installs a whole modpack (#6743). */
    installs_pack: boolean;
    /** The last start never came online, and it's off now. */
    start_failed: boolean;
    /** Admins: what the app was told. Everyone else: what to do next. */
    error: string | null;
    /** Admins only. */
    error_label: string | null;
    can_start: boolean;
    /** Why Start can't work right now (#6742); `login`: logging in lifts it. */
    start_blocked: { reason: string; login: boolean } | null;
    can_stop: boolean;
    can_force_delete: boolean;
};

/** App\Servers\RunningNow (#6744), admins only. */
export type RunningNow = {
    count: number;
    /** EUR an hour, VAT included, of the VPSes whose price is known; null when none is. */
    hourly: number | null;
    unpriced: number;
    /** By server id. PHP sends an empty map as []. */
    runs: Record<number, { since: string | null; by: string | null }> | [];
};

export type ServerTypePrice = {
    hourly: string;
    monthly: string;
    /** Gross monthly EUR, for sorting. */
    sort: number;
};

export type ServerTypeOption = {
    name: string;
    label: string;
    /** The provider's category, e.g. "Shared vCPU" (#5321). */
    group: string;
    /** Only the locations where the type can still be ordered. */
    prices: Record<string, ServerTypePrice>;
};

export type ServerCatalog = {
    types: ServerTypeOption[];
    locations: { name: string; label: string }[];
    defaults: { server_type: string | null; location: string | null };
    error: string | null;
};

// Limits on starts by guests (#5526), from App\Servers\GuestStarts::props().
export type GuestStartLimits = {
    per_day: number;
    free_slots: number;
    max_running: number;
    used_today: number | null;
    // Starts by joining a Wake on join server (#7200), from App\Servers\JoinStarts.
    joins_per_day: number;
    joins_today: number | null;
};

// The watchdog's defaults for giving up on a start, in minutes (ServerController::bootTimeouts()).
export type BootTimeouts = {
    default: number;
    pack_install: number;
    // Extra minutes per started GB of saved world.
    per_gb: number;
    max: number;
    // Edit page: what this server gets now, its saved world included.
    server_default: number | null;
};

export type ServerDefinition = {
    id: number;
    name: string;
    slug: string;
    description: string | null;
    visibility: Visibility;
    /** A link-only server's share link (#5462), else null. */
    share_url?: string | null;
    /** Link-only, but its link was saved under another APP_KEY and can't be shown (#6587). */
    share_link_unreadable?: boolean;
    icon_url: string | null;
    server_type: string;
    location: string;
    /** Tried in order when its location has no room for the type. */
    fallback_locations?: string[] | null;
    start_command: string;
    java_version: number;
    idle_minutes: number;
    boot_timeout_minutes?: number | null;
    max_uptime_hours?: number | null;
    extra_ports?: string | null;
    subdomain: string | null;
    wake_on_join?: boolean;
    eula_accepted_at?: string | null;
    eula_accepted_by?: string | null;
    software: SoftwareValue;
    minecraft_version: string | null;
    /** Modpacks (#5352). */
    pack_url?: string | null;
    pack_sha256?: string | null;
    modrinth_project_id?: string | null;
    modrinth_version_id?: string | null;
    modrinth_title?: string | null;
    heap_mb?: number | null;
    /** A stop saved its world, so only an update or rollback moves the version (#6115). */
    version_locked?: boolean;
    /** A modpack with a saved world: only an update changes the pack (#7095). */
    pack_locked?: boolean;
};

/** App\Servers\VersionUpdates::props() (#6115). Versions to and from other software are "Paper 26.3" (#6553). */
export type ServerUpdate = {
    current: string;
    /** Paper's build; null when unknown or for other software. */
    current_build: number | null;
    has_world: boolean;
    /** Newer than the current one, newest first. */
    versions: string[];
    latest: string | null;
    newest_build: number | null;
    build_available: boolean;
    error: string | null;
    rollback: ServerRollback | null;
} & UpdateProgress;

/** A server's updates: the one that waits, the one that runs, the last one. */
export type UpdateProgress = {
    queued: string | null;
    running: {
        to: string;
        state: 'waiting' | 'installing' | 'started' | 'saved' | 'failed';
        maintenance: boolean;
    } | null;
    last: {
        to: string;
        state: 'saved' | 'failed';
        error: string | null;
        at: string | null;
    } | null;
};

/** App\Servers\PackUpdates::props() (#7095). */
export type PackUpdate = {
    kind: 'pack_url' | 'modrinth';
    current: string;
    has_world: boolean;
    pack_url: string | null;
    /** Modrinth: newer than the current one, newest first. */
    versions: { id: string; label: string }[];
    error: string | null;
    /** Files changed in the app that the new pack replaces. */
    lost: string[];
    /** What the last update replaced. */
    replaced: string[];
} & UpdateProgress;

/** The world "Roll back" goes to: from before an update, or before starting over (#6571). */
export type ServerRollback = {
    version: string;
    update_to: string | null;
    saved_at: string | null;
    start_over: boolean;
    /** Going back drops what waits in the file manager. */
    drops_edits: boolean;
};

/** App\Servers\ServerConfigForm::props() (#5377). */
export type ServerConfig = {
    /** Each common setting as the next start will have it (the change, else the world's). */
    values: Record<string, string>;
    /** The world's own value of each common setting ('' when it has none). */
    world: Record<string, string>;
    /** The admin's other key=value changes, one per line. */
    extra: string;
    /** The world's other settings, shown read-only. */
    world_other: string[];
    whitelist: string;
    ops: string;
    run_sh: string;
    run_sh_pack: string | null;
    run_sh_changed: boolean;
    user_jvm_args: string;
    user_jvm_args_pack: string | null;
    user_jvm_args_changed: boolean;
    has_world_files: boolean;
    has_world: boolean;
};

export type SoftwareValue =
    | 'custom'
    | 'vanilla'
    | 'paper'
    | 'fabric'
    | 'pack_url'
    | 'modrinth';

/** What App\Http\Controllers\Admin\ServerController::softwareOptions() sends (#5351). */
export type SoftwareOptions = {
    options: { value: SoftwareValue; label: string }[];
    /** Newest first; empty when the source couldn't be reached. */
    versions: Record<string, string[]>;
    error: string | null;
};
