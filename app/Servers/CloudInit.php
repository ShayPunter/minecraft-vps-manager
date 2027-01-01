<?php

namespace App\Servers;

use App\Models\Server;
use InvalidArgumentException;

/**
 * The cloud-init user data a server's VPS boots with: install Java, make a `minecraft`
 * user, and run the server under a systemd unit named after the slug.
 *
 * Written as JSON (valid YAML) so no value can break out of the document, file bodies are
 * base64, and commands are argv lists (cloud-init runs those without a shell). The only
 * thing a shell ever sees is the admin's start command, on purpose, inside the start
 * script on the server's own VPS. The slug is checked against Server::SLUG_PATTERN again here.
 */
class CloudInit
{
    public const BASE_DIR = '/opt/minecraft';

    /**
     * @param  SshKeyPair|null  $hostKey  the VPS's SSH host key, made by the app for this run
     *                                    (#5527) so the first login can check it; sshd gets
     *                                    only this one (no other types generated)
     * @param  int|null  $javaVersion  another Java than the server's own, for a run that updates it (#6115)
     * @param  string|null  $startCommand  another start command, for a run that changes the software (#6553)
     */
    public static function for(Server $server, ?SshKeyPair $hostKey = null, ?int $javaVersion = null, ?string $startCommand = null): string
    {
        $java = $javaVersion ?? $server->java_version;

        if (preg_match(Server::SLUG_PATTERN, $server->slug) !== 1) {
            throw new InvalidArgumentException("Refusing to build cloud-init for slug [{$server->slug}].");
        }

        if (! in_array($java, config('minecraft.java_versions'), true)) {
            throw new InvalidArgumentException("Unsupported Java version [{$java}].");
        }

        $dir = self::BASE_DIR.'/'.$server->slug;
        $unit = self::unitName($server);

        $config = [
            'package_update' => true,
            // zip/unzip pack and unpack worlds (#5288, WorldSync); curl (FTP storage) and
            // the OpenSSH sftp client are in Hetzner's Ubuntu image already.
            // ufw is the firewall prepare.sh switches on (#7212).
            'packages' => ["openjdk-{$java}-jre-headless", 'zip', 'unzip', 'ufw'],
            'write_files' => [
                [
                    'path' => '/usr/local/bin/mvm-start',
                    'permissions' => '0755',
                    'encoding' => 'b64',
                    'content' => base64_encode(self::startScript($dir, $startCommand ?? $server->start_command)),
                ],
                [
                    'path' => "/etc/systemd/system/{$unit}",
                    'permissions' => '0644',
                    'encoding' => 'b64',
                    'content' => base64_encode(self::unit($server->slug, $dir)),
                ],
                // Nothing of Minecraft's user may start by itself after a stop (#7205).
                ['path' => '/etc/cron.deny', 'append' => true, 'permissions' => '0644', 'content' => "minecraft\n"],
                ['path' => '/etc/at.deny', 'append' => true, 'permissions' => '0644', 'content' => "minecraft\n"],
            ],
            'runcmd' => [
                ['useradd', '--system', '--home-dir', self::BASE_DIR, '--shell', '/usr/sbin/nologin', 'minecraft'],
                ['mkdir', '-p', $dir],
                ['chown', '-R', 'minecraft:minecraft', self::BASE_DIR],
                // Not enabled or started here (#5288): the app logs in once this has finished,
                // puts the saved world in place and starts the unit (WorldSync's prepare.sh).
                // Not enabled at all, so a reboot can't start an empty world that a stop
                // would then save over the real one.
                ['systemctl', 'daemon-reload'],
            ],
        ];

        if ($hostKey !== null) {
            $config['ssh_deletekeys'] = true;
            $config['ssh_genkeytypes'] = [];
            $config['ssh_keys'] = [
                'ed25519_private' => $hostKey->privateKey,
                'ed25519_public' => $hostKey->publicKey,
            ];
        }

        return "#cloud-config\n".json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * Run as root over SSH by the watchdog: stop Minecraft (saving the world), flush the disk,
     * and fail unless systemd says the stop was clean (not killed after TimeoutStopSec).
     */
    public static function stopCommand(Server $server, bool $acceptUnclean = false): string
    {
        if (preg_match(Server::SLUG_PATTERN, $server->slug) !== 1) {
            throw new InvalidArgumentException("Refusing to build a stop command for slug [{$server->slug}].");
        }

        $unit = self::unitName($server);

        // After a crash loop (CrashGuard) the last Result is the crash, not this stop: the
        // world on disk is the last save either way, so it's saved instead of keeping the VPS.
        return 'systemctl stop '.$unit.'; r=$(systemctl show -p Result --value '.$unit.'); sync; echo "result=$r"; [ "$r" = success ]'
            .($acceptUnclean ? '; true' : '');
    }

    /**
     * CrashGuard: the VPS's clock, systemd's view of the unit (timestamps as @unix) and how
     * many sockets listen on Minecraft's port. Parsed by UnitHealth.
     */
    public static function healthCommand(Server $server): string
    {
        $unit = self::checkedUnit($server);
        $port = (int) config('minecraft.port');

        return 'date +%s; systemctl show -p ActiveState -p SubState -p Result -p ExecMainStatus -p ActiveEnterTimestamp --timestamp=unix '
            .$unit."; ss -Hltn 'sport = :{$port}' | wc -l";
    }

    /** CrashGuard: Minecraft isn't running at all. */
    public static function startCommand(Server $server): string
    {
        return 'systemctl start '.self::checkedUnit($server);
    }

    /** CrashGuard: running but not answering. SIGTERM first (it saves if it can), killed after TimeoutStopSec. */
    public static function restartCommand(Server $server): string
    {
        return 'systemctl restart '.self::checkedUnit($server);
    }

    /** An admin's restart (LiveFiles): the same, without waiting for it. */
    public static function restartSoonCommand(Server $server): string
    {
        return 'systemctl restart --no-block '.self::checkedUnit($server);
    }

    private static function checkedUnit(Server $server): string
    {
        if (preg_match(Server::SLUG_PATTERN, $server->slug) !== 1) {
            throw new InvalidArgumentException("Refusing a systemctl command for slug [{$server->slug}].");
        }

        return self::unitName($server);
    }

    /**
     * How many times systemd has restarted Minecraft since the VPS booted (#5376), as a bare number.
     */
    public static function restartsCommand(Server $server): string
    {
        if (preg_match(Server::SLUG_PATTERN, $server->slug) !== 1) {
            throw new InvalidArgumentException("Refusing a restart check for slug [{$server->slug}].");
        }

        return 'systemctl show -p NRestarts --value '.self::unitName($server);
    }

    /**
     * What Minecraft printed so far (#6115), with systemd's own lines about the unit: an update
     * counts only once it says "Done". Long lines are cut; the port opens well before that line.
     */
    public static function journalCommand(Server $server): string
    {
        return 'journalctl -u '.self::checkedUnit($server).' -n 2000 -o short-iso --no-pager 2>/dev/null | cut -b 1-500';
    }

    public static function unitName(Server $server): string
    {
        return "minecraft-{$server->slug}.service";
    }

    private static function startScript(string $dir, string $startCommand): string
    {
        $command = str_replace(["\r", "\n"], ' ', $startCommand);

        // Single quotes by hand, not escapeshellarg(): that quotes for the OS PHP runs on
        // (double quotes on Windows), and this script runs on Linux. $dir is BASE_DIR plus a
        // slug that passed SLUG_PATTERN, so it holds no quote.
        return "#!/bin/sh\nset -e\ncd '{$dir}'\nexec {$command}\n";
    }

    private static function unit(string $slug, string $dir): string
    {
        return <<<UNIT
            [Unit]
            Description=Minecraft server {$slug}
            After=network-online.target
            Wants=network-online.target

            [Service]
            User=minecraft
            WorkingDirectory={$dir}
            ExecStart=/usr/local/bin/mvm-start
            # Back up after any exit, a clean one too (a mod's crash handler, /stop): the app
            # owns the server's lifetime, and a stop through systemctl is never restarted.
            Restart=always
            RestartSec=10
            # The watchdog stops the server with systemctl stop: SIGTERM runs Minecraft's
            # shutdown hook, which saves every world. Java then exits 143, which is a clean
            # stop. Big modpacks can take a while to save before systemd gives up and kills it.
            SuccessExitStatus=0 143
            TimeoutStopSec=300
            # journald keeps every line: by default it drops a service's output past 10,000
            # lines in 30 s, and a big modpack's boot prints more (Shay, Nov 29).
            LogRateLimitIntervalSec=0
            # The cloud's own data about this VPS is for root only (#7205; prepare.sh has a
            # firewall rule for the same).
            IPAddressDeny=169.254.169.254

            [Install]
            WantedBy=multi-user.target

            UNIT;
    }
}
