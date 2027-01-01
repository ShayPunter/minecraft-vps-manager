<?php

namespace App\Servers;

use InvalidArgumentException;

/**
 * The firewall on a server's own VPS (#7212): ufw, so it's the same with every provider. Open
 * to everyone: Minecraft's port and the server's extra ports. SSH: only for the address the app
 * itself logs in from, as the VPS sees it. Everything else that comes in is refused; what goes
 * out isn't touched.
 *
 * A mistake in the SSH rule would lock the app out of a VPS with a world on it. So the script
 * sets a timer that switches the firewall off again, and only the app's next login (CONFIRM,
 * ServerLauncher::prepare()) ends that timer. A start isn't done before that login worked.
 */
class Firewall
{
    public const MAX_PORTS = 10;

    /** The app has this long to log in again. Shorter than any server's start limit. */
    public const UNDO_SECONDS = 180;

    private const OFF_FILE = WorldSync::DIR.'/firewall-off';

    public const CONFIRM = 'if [ -e '.self::OFF_FILE.' ]; then echo firewall=off; elif systemctl stop mvm-firewall-undo.timer; then echo firewall=on; else echo firewall=unknown; fi';

    /**
     * "24454/udp, 8123" => ['24454/udp', '8123']; a bare number is both TCP and UDP.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException with a message for the form
     */
    public static function ports(?string $typed): array
    {
        $ports = [];

        foreach (preg_split('/[\s,]+/', strtolower(trim((string) $typed)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $entry) {
            if (preg_match('#^([1-9][0-9]{0,4})(/tcp|/udp)?$#D', $entry, $m) !== 1 || (int) $m[1] > 65535) {
                throw new InvalidArgumentException('Write ports as 24454/udp, 8123/tcp or just 8123 for both, with commas between them.');
            }

            if ($m[1] === '22') {
                throw new InvalidArgumentException('Port 22 is SSH, which only this app can reach.');
            }

            $ports[] = $entry;
        }

        $ports = array_values(array_unique($ports));

        if (count($ports) > self::MAX_PORTS) {
            throw new InvalidArgumentException('That\'s more than '.self::MAX_PORTS.' ports.');
        }

        return $ports;
    }

    /**
     * prepare.sh, right before Minecraft starts. A VPS where it can't be switched on starts
     * without it, and the server's log says so.
     */
    public static function script(int $minecraftPort, ?string $extraPorts): string
    {
        $open = implode(' ', ["{$minecraftPort}/tcp", ...self::ports($extraPorts)]);

        return "# The firewall (#7212): this app's SSH, Minecraft and the server's extra ports come in.\n"
            ."OPEN='{$open}'\nUNDO=".self::UNDO_SECONDS."\nOFF='".self::OFF_FILE."'\n"
            .<<<'SH'
            firewall_on() {
                app=${SSH_CONNECTION%% *}
                case "$app" in
                    ''|*[!0-9a-fA-F.:]*) echo "Can't tell which address the app logs in from."; return 1 ;;
                esac
                command -v ufw >/dev/null 2>&1 || { echo "ufw isn't installed."; return 1; }
                ufw --force reset >/dev/null || return 1
                ufw default deny incoming >/dev/null || return 1
                ufw default allow outgoing >/dev/null || return 1
                ufw allow proto tcp from "$app" to any port 22 >/dev/null || return 1
                for port in $OPEN; do ufw allow "$port" >/dev/null || return 1; done
                # Off again by itself, unless the app logs in and ends this timer.
                systemctl stop mvm-firewall-undo.timer >/dev/null 2>&1 || true
                systemd-run --quiet --collect --unit=mvm-firewall-undo --on-active="$UNDO" /bin/sh -c "ufw --force disable; touch $OFF" || return 1
                ufw --force enable >/dev/null || return 1
            }
            if [ -e "$OFF" ]; then
                echo "The firewall stays off: the app couldn't log in with it on."
            elif firewall_on; then
                echo "The firewall is on. Open to everyone: $OPEN."
            else
                ufw --force disable >/dev/null 2>&1 || true
                touch "$OFF"
                echo "The firewall couldn't be switched on; starting without it."
            fi

            SH;
    }
}
