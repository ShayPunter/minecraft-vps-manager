<?php

return [
    // Spending guard (#5276): at most this many VPSes at once, across every server.
    // `?:`, not env()'s default: an empty `MVM_MAX_RUNNING=` line would skip it.
    'max_running' => (int) (env('MVM_MAX_RUNNING') ?: 2),

    // Starts by guests (not signed in: a public server's card, a share link) (#5526): each
    // server may be started this often a day (UTC) by guests (0 = guests can't start), and
    // a guest start must leave this many of the max_running slots free for signed-in players.
    'guest_starts_per_day' => is_numeric(env('MVM_GUEST_STARTS_PER_DAY')) ? (int) env('MVM_GUEST_STARTS_PER_DAY') : 3,
    'guest_free_slots' => is_numeric(env('MVM_GUEST_FREE_SLOTS')) ? (int) env('MVM_GUEST_FREE_SLOTS') : 1,

    // Starts by joining a Wake on join server (#7200): this often a day (UTC) per server
    // (0 = never), and only while guest_free_slots stay free.
    'join_starts_per_day' => is_numeric(env('MVM_JOIN_STARTS_PER_DAY')) ? (int) env('MVM_JOIN_STARTS_PER_DAY') : 10,

    // How often (seconds) a page view may ask the provider how a starting VPS is doing.
    // The scheduler's servers:advance runs every minute whether anyone is looking or not.
    'check_interval' => is_numeric(env('MVM_CHECK_INTERVAL')) ? (int) env('MVM_CHECK_INTERVAL') : 10,

    // Default for new servers (#5276): the cheapest type with at least this much RAM,
    // in the first location in this country.
    'default_memory_gb' => 8,
    'default_country' => 'DE',

    // Minecraft's port, used to tell when a server is up.
    'port' => 25565,

    // Wake on join (#5620): the port `servers:waker` listens on. A DNS name can only send
    // players to 25565, so change it only to try the waker out locally.
    'waker_port' => (int) (env('MVM_WAKER_PORT') ?: 25565),

    // Watchdog (#5283). Idle minutes before a stop are set per server (default 15).
    // A run that isn't online this long after Start is deleted and marked failed. A server's
    // own "Give up on a start after" (servers.boot_timeout_minutes) replaces both of these.
    'boot_timeout_minutes' => (int) (env('MVM_BOOT_TIMEOUT_MINUTES') ?: 20),
    // A start that installs a modpack (#5352) downloads it, every mod and runs the loader's
    // installer first (All the Mods 10: 1.26 GB), then a first boot of hundreds of mods, so
    // it gets longer (45 until Nov 29: ATM10 To the Sky needed more).
    'pack_boot_timeout_minutes' => (int) (env('MVM_PACK_BOOT_TIMEOUT_MINUTES') ?: 60),
    // The most an admin can set on a server: a start that hangs costs a VPS this long.
    'max_boot_timeout_minutes' => 180,
    // A start whose VPS isn't made and running this long after Start fails then, whatever the
    // boot timeout (Shay, Nov 29: "if a vps cant be provisioned it should fail and not remain
    // stuck"). Making one takes seconds and booting a minute or two, so this only trips when
    // the queue worker is down or busy, or Hetzner took the order but never started the VPS.
    'vps_timeout_minutes' => (int) (env('MVM_VPS_TIMEOUT_MINUTES') ?: 10),
    // A saved world adds this many minutes per started GB to both the boot timeout and
    // prepare.sh's own limit (Shay, Nov 29: a 17 GB world takes far longer than a 2 GB one).
    // prepare.sh downloads it, hashes it, test-reads the zip and unpacks it: four passes.
    'world_minutes_per_gb' => (int) (env('MVM_WORLD_MINUTES_PER_GB') ?: 2),
    // A start is given up as soon as systemd has restarted a crashing Minecraft this often (#5376).
    // Online (CrashGuard, Shay, Nov 29): this many restarts, systemd's or the app's, within
    // online_crash_window_minutes stop the run (the world is saved). For modpacks the window is
    // longer: crash_loop_restarts times their grace time (CrashGuard::windowMinutes()).
    'crash_loop_restarts' => 3,
    'online_crash_window_minutes' => 30,
    // An online server that missed this many minute pings in a row gets checked over SSH
    // and started or restarted (CrashGuard).
    'unresponsive_restart_minutes' => (int) (env('MVM_UNRESPONSIVE_RESTART_MINUTES') ?: 3),
    // How long a (re)started Minecraft may load before it counts as hung; modpacks load longer.
    'restart_grace_minutes' => 10,
    'pack_restart_grace_minutes' => 20,
    // Alert once when a run has been up longer than this (#5276: 8 hours).
    'max_run_hours' => (int) (env('MVM_MAX_RUN_HOURS') ?: 8),
    // A stop still "stopping" this long after its save.sh limit (Server::stuckStopMinutes(): the
    // worker died) becomes stop_failed. The margin covers the SSH stop (6 min) and the delete.
    'stuck_stop_margin_minutes' => 15,
    // World storage (#5288), in seconds: prepare.sh waits for cloud-init and downloads the world;
    // save.sh zips, uploads and reads the world back. Below PrepareServerRun's and
    // StopServerRun's job timeouts, which are below the queue's retry_after. prepare.sh gets
    // world_minutes_per_gb on top for the saved world (Server::prepareTimeoutSeconds()), and
    // save.sh too, by the last saved world's size (Server::saveTimeoutSeconds()), at most
    // max_save_minutes.
    'prepare_timeout' => 1200,
    'pack_prepare_timeout' => 2400,
    'save_timeout' => 2400,
    'max_save_minutes' => 180,
    // Where alerts go: this address (else every admin's email), plus a Discord webhook if set.
    'alert_mail' => env('MVM_ALERT_MAIL') ?: null,
    'alert_discord_webhook' => env('MVM_ALERT_DISCORD_WEBHOOK') ?: null,

    // Called after every watchdog pass, so a service outside warns when the calls stop (#9347).
    'outside_check_url' => env('MVM_OUTSIDE_CHECK_URL') ?: null,

    // Java versions offered on the server form (Ubuntu 24.04 openjdk packages).
    'java_versions' => [17, 21, 25],
];
