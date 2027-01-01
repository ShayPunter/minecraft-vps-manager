<?php

namespace App\Servers;

use App\Minecraft\Software;
use App\Models\Server;

/**
 * What saving the server form changed, and when it counts (#6750). A stopped server has
 * nothing to wait for, so this only speaks up while one runs: the watchdog and the pages read
 * some settings live, and the rest is only read by the next start.
 */
class SavedSettings
{
    /** Read live: the pages, the share link, and the watchdog every minute. */
    private const NOW = [
        'name' => 'name',
        'description' => 'description',
        'visibility' => 'visibility',
        'icon_url' => 'icon',
        'idle_minutes' => 'idle time',
        'boot_timeout_minutes' => 'start limit',
        'max_uptime_hours' => 'maximum uptime',
    ];

    /** Read by the next start. (The slug can't change while it runs, #6730.) */
    private const NEXT_START = [
        'location' => 'location',
        'fallback_locations' => 'fallback locations',
        'server_type' => 'server type',
        'software' => 'software',
        'minecraft_version' => 'Minecraft version',
        'pack_url' => 'modpack',
        'pack_sha256' => 'modpack',
        'modrinth_project_id' => 'modpack',
        'modrinth_version_id' => 'modpack',
        'start_command' => 'start command',
        'java_version' => 'Java version',
        'eula_accepted_at' => 'EULA',
        'subdomain' => 'subdomain',
        'extra_ports' => 'extra ports',
        'properties' => 'server.properties',
        'whitelist' => 'whitelist',
        'ops' => 'operators',
        'run_sh' => 'run.sh',
        'user_jvm_args' => 'user_jvm_args.txt',
    ];

    /** @var array<string, mixed> */
    private array $before;

    private function __construct(private readonly Server $server)
    {
        $this->before = $this->values();
    }

    /** Call it before anything is saved. */
    public static function watch(Server $server): self
    {
        return new self($server);
    }

    /**
     * " Applied now: idle time. From the next start: server type.", or '' when it's stopped.
     */
    public function summary(): string
    {
        if (! $this->server->activeRun()->exists()) {
            return '';
        }

        $changed = $this->changed();
        $text = '';

        foreach ([
            'Applied now' => self::NOW,
            'From the next start' => self::NEXT_START,
            // Its name only points at the waker while it's stopped (#5620).
            'Once it stops' => ['wake_on_join' => 'Wake on join'],
        ] as $when => $labels) {
            $names = array_unique(array_filter($labels, fn (string $key): bool => in_array($key, $changed, true), ARRAY_FILTER_USE_KEY));

            if ($names !== []) {
                $text .= " {$when}: ".implode(', ', $names).'.';
            }
        }

        return $text;
    }

    /**
     * @return list<string>
     */
    private function changed(): array
    {
        $changed = [];

        foreach ($this->values() as $key => $value) {
            $old = $this->before[$key];

            // Lists loosely: MySQL's JSON columns don't keep the order of an object's keys.
            $same = is_array($value) || is_array($old)
                ? ($value ?? []) == ($old ?? [])
                : $value === $old;

            if (! $same && ! $this->followsAnother($key)) {
                $changed[] = $key;
            }
        }

        return $changed;
    }

    /** The app works these out from the software and the server type, unless the admin sets them. */
    private function followsAnother(string $key): bool
    {
        return match ($key) {
            'start_command' => $this->server->software !== Software::Custom,
            'java_version' => ! in_array($this->server->software, [Software::Custom, Software::PackUrl], true),
            'minecraft_version' => $this->server->software->isPack(),
            default => false,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function values(): array
    {
        $values = [];

        foreach ([...array_keys(self::NOW), ...array_keys(self::NEXT_START), 'wake_on_join'] as $key) {
            $values[$key] = $key === 'eula_accepted_at'
                ? $this->server->eula_accepted_at !== null
                : $this->server->getAttribute($key);
        }

        return $values;
    }
}
