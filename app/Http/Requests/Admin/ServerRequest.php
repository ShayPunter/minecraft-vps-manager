<?php

namespace App\Http\Requests\Admin;

use App\Cloud\CloudException;
use App\Dns\Dns;
use App\Enums\Visibility;
use App\Minecraft\Installer;
use App\Minecraft\InstallPlan;
use App\Minecraft\Modrinth\ModrinthException;
use App\Minecraft\Modrinth\ModrinthSource;
use App\Minecraft\Modrinth\ModrinthVersion;
use App\Minecraft\Packs\PackPlan;
use App\Minecraft\Software;
use App\Minecraft\VersionSource;
use App\Minecraft\VersionSourceException;
use App\Models\Server;
use App\Servers\Firewall;
use App\Servers\ServerCatalog;
use App\Servers\ServerConfigForm;
use App\Servers\UpdateRefused;
use App\Servers\VersionUpdates;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

/**
 * Create and edit a server. Admin-only (the route group), so authorize() just checks that.
 */
class ServerRequest extends FormRequest
{
    private const PACK_FIELDS = ['pack_url', 'pack_sha256', 'modrinth_project_id', 'modrinth_version_id'];

    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    protected function prepareForValidation(): void
    {
        $server = $this->route('server');

        // Once a stop has saved its world, the version is what that world runs, and only an
        // update or a rollback moves it (#6115). An uploaded world's version is the admin's word.
        if ($server instanceof Server && ! $this->startsOver() && $server->versionIsLocked() && $this->input('software') === $server->software->value) {
            $this->merge(['minecraft_version' => $server->minecraft_version]);
        }

        // The page doesn't send a locked pack (#7095). One that is sent is checked in after().
        if ($server instanceof Server && ! $this->startsOver() && $server->packIsLocked() && $this->input('software') === $server->software->value) {
            $this->merge(array_diff_key($server->only(self::PACK_FIELDS), $this->all()));
        }

        $this->merge([
            'slug' => is_string($this->input('slug')) ? strtolower(trim($this->input('slug'))) : $this->input('slug'),
            'visibility' => filled($this->input('visibility')) ? $this->input('visibility') : Visibility::Private->value,
            'eula' => $this->boolean('eula'),
            // Left out, it's a custom server, as every server was before #5351.
            'software' => filled($this->input('software')) ? $this->input('software') : Software::Custom->value,
            'icon_url' => filled($this->input('icon_url')) ? $this->input('icon_url') : null,
            'pack_sha256' => PackPlan::cleanSha256($this->input('pack_sha256')),
            'description' => filled($this->input('description')) ? $this->input('description') : null,
            'subdomain' => $this->normalisedSubdomain(),
            'wake_on_join' => $this->boolean('wake_on_join'),
        ]);
    }

    public static function slugInUse(Server $server): string
    {
        return "Stop {$server->name} first: its slug can't change while it's running.";
    }

    /**
     * "Start over" ticked for a server with a saved world (#6571): its files go, so nothing about
     * the old ones limits what can be picked.
     */
    public function startsOver(): bool
    {
        $server = $this->route('server');

        return $server instanceof Server && $server->current_world_archive_id !== null && $this->boolean('start_over');
    }

    /**
     * Lowercase, no trailing dot, and a full name inside the zone ("atm9.example.com") cut
     * down to the part before the domain.
     */
    private function normalisedSubdomain(): ?string
    {
        $value = $this->input('subdomain');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $value = rtrim(strtolower(trim($value)), '.');
        $domain = app(Dns::class)->saved()?->domain;

        if ($domain !== null && str_ends_with($value, '.'.$domain)) {
            $value = substr($value, 0, -strlen('.'.$domain));
        }

        return $value;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $server = $this->route('server');

        return [
            'name' => ['required', 'string', 'max:100'],
            'slug' => [
                'required', 'string', 'max:40', 'regex:'.Server::SLUG_PATTERN,
                Rule::unique(Server::class, 'slug')->ignore($server instanceof Server ? $server->id : null),
            ],
            'description' => ['nullable', 'string', 'max:500'],
            'visibility' => ['required', Rule::enum(Visibility::class)],
            // The Minecraft EULA (#5367): ticked, starts write eula.txt with eula=true.
            'eula' => ['boolean'],
            'start_over' => ['nullable', 'boolean'],
            'icon_url' => ['nullable', 'string', 'max:2048', 'url:https'],
            'server_type' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            'location' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            // Tried in order when the location has no room for the type (Shay, Nov 29).
            'fallback_locations' => ['nullable', 'array', 'max:10'],
            'fallback_locations.*' => ['string', 'max:64', 'regex:/^[a-z0-9-]+$/'],
            // A shell command line that runs on the server's own VPS (an admin's choice).
            // One line only: a newline would start a second command in the start script.
            // What it runs (#5351). For Vanilla/Paper/Fabric the app sets the start command
            // and Java itself (resolveInstall()), so the form's fields for those are ignored.
            'software' => ['required', Rule::enum(Software::class)],
            'minecraft_version' => ['exclude_unless:software,vanilla,paper,fabric', 'required', 'string', 'max:40', 'regex:'.InstallPlan::VERSION_PATTERN],
            'start_command' => ['exclude_unless:software,custom', 'required', 'string', 'max:500', 'not_regex:/[\r\n\0]/'],
            // A server-pack URL doesn't say which Java it needs, so the admin picks it (#5352).
            'java_version' => ['exclude_unless:software,custom,pack_url', 'required', 'integer', Rule::in(config('minecraft.java_versions'))],
            'pack_url' => ['exclude_unless:software,pack_url', 'required', 'string', 'max:2048', 'url:https', 'regex:'.PackPlan::URL_PATTERN],
            'pack_sha256' => ['exclude_unless:software,pack_url', 'nullable', 'string', 'regex:'.PackPlan::SHA256_PATTERN],
            'modrinth_project_id' => ['exclude_unless:software,modrinth', 'required', 'string', 'regex:'.ModrinthVersion::ID_PATTERN],
            'modrinth_version_id' => ['exclude_unless:software,modrinth', 'required', 'string', 'regex:'.ModrinthVersion::ID_PATTERN],
            'idle_minutes' => ['required', 'integer', 'min:5', 'max:240'],
            // Blank = the defaults (Server::bootTimeoutMinutes()).
            'boot_timeout_minutes' => ['nullable', 'integer', 'min:10', 'max:'.config('minecraft.max_boot_timeout_minutes')],
            // Blank = no limit (#7837). A month at most.
            'max_uptime_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            // What the VPS's firewall opens next to Minecraft's port (#7212). Blank = nothing.
            'extra_ports' => ['nullable', 'string', 'max:200', function (string $attribute, mixed $value, Closure $fail): void {
                try {
                    Firewall::ports(is_string($value) ? $value : '');
                } catch (InvalidArgumentException $e) {
                    $fail($e->getMessage());
                }
            }],
            'subdomain' => [
                'nullable', 'string', 'max:190', 'regex:'.Server::SUBDOMAIN_PATTERN,
                Rule::unique(Server::class, 'subdomain')->ignore($server instanceof Server ? $server->id : null),
            ],
            // While stopped, its name points at the waker and a join starts it (#5620).
            'wake_on_join' => ['boolean'],
            // server.properties, whitelist/ops, run.sh / user_jvm_args.txt (#5377).
            ...ServerConfigForm::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'slug.regex' => 'Use lowercase letters, digits and single dashes only (e.g. all-the-mods-9).',
            'start_command.not_regex' => 'Keep the start command on one line.',
            'subdomain.regex' => 'Use lowercase letters, digits and dashes, with dots between parts (e.g. atm9 or mc.atm9).',
            'subdomain.unique' => 'Another server already uses that name.',
            'minecraft_version.required' => 'Pick a Minecraft version.',
            'pack_url.required' => 'Paste the server pack\'s download link.',
            'pack_url.url' => 'Use the https link to the server pack\'s zip.',
            'pack_url.regex' => 'Use the https link to the server pack\'s zip, without spaces or quotes.',
            'pack_sha256.regex' => 'A SHA-256 is 64 characters: digits and the letters a to f.',
            'modrinth_project_id.required' => 'Search for a modpack and pick one.',
            'modrinth_project_id.regex' => 'Search for a modpack and pick one.',
            'modrinth_version_id.required' => 'Pick a version of the modpack.',
            'modrinth_version_id.regex' => 'Pick a version of the modpack.',
            ...ServerConfigForm::messages(),
        ];
    }

    /** @var array<string, mixed>|null the start command, Java and pack fields worked out for an install */
    private ?array $installSettings = null;

    /**
     * Other software for a server with a saved world (#6553): an update for the next start
     * (VersionUpdates::queue()), so until then the server stays what its world runs.
     *
     * @var array{software: Software, version: string}|null
     */
    private ?array $softwareChange = null;

    /** @return array{software: Software, version: string}|null */
    public function softwareChange(): ?array
    {
        return $this->softwareChange;
    }

    /** @var array<string, mixed>|null what ServerConfigForm worked out (#5377) */
    private ?array $config = null;

    /**
     * The validated attributes to save: the start command and Java worked out for an
     * installed server, no Minecraft version for a custom one, and only the config changes
     * that differ from the saved world.
     *
     * @return array<string, mixed>
     */
    public function serverAttributes(): array
    {
        $attributes = $this->safe()->except(['eula', 'start_over', ...array_keys(ServerConfigForm::rules())]);
        $software = Software::tryFrom((string) ($attributes['software'] ?? ''));

        if ($software === Software::Custom || $software === Software::PackUrl) {
            $attributes['minecraft_version'] = null;
        }

        // Only the chosen software's own fields are kept (#5352).
        if ($software !== Software::PackUrl) {
            $attributes['pack_url'] = null;
            $attributes['pack_sha256'] = null;
        }

        if ($software !== Software::Modrinth) {
            $attributes = [...$attributes, 'modrinth_project_id' => null, 'modrinth_version_id' => null, 'modrinth_title' => null];
        }

        if ($software === null || ! $software->isPack()) {
            $attributes['heap_mb'] = null;
        }

        // None ticked = none (the field isn't sent at all then). Its own location and
        // repeats are dropped, the order kept.
        $fallbacks = array_values(array_unique(array_diff(
            array_map(strval(...), (array) ($attributes['fallback_locations'] ?? [])),
            [(string) ($attributes['location'] ?? '')],
        )));
        $attributes['fallback_locations'] = $fallbacks === [] ? null : $fallbacks;

        return [...$attributes, ...($this->installSettings ?? []), ...($this->config ?? [])];
    }

    /**
     * When the provider's list is available, the type must exist there and be sold in the location.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $subdomain = $this->input('subdomain');
                $domain = app(Dns::class)->saved()?->domain;

                if (is_string($subdomain) && $domain !== null && ! $validator->errors()->has('subdomain')) {
                    $name = "{$subdomain}.{$domain}";
                    $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

                    if ($name === $appHost) {
                        $validator->errors()->add('subdomain', "{$name} is this app's own address. Pick another name.");
                    } elseif (strlen($name) > 253) {
                        $validator->errors()->add('subdomain', 'That name is too long for DNS.');
                    }
                }

                // Players wake it by joining its name (#5620), so it needs one.
                if ($this->boolean('wake_on_join') && ! is_string($subdomain)) {
                    $validator->errors()->add('wake_on_join', 'Give it a subdomain first: players join that name to wake it.');
                }
            },
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['server_type', 'location'])) {
                    return;
                }

                $catalog = app(ServerCatalog::class);

                try {
                    $type = $catalog->findType((string) $this->input('server_type'));
                    $locations = array_map(fn ($location) => $location->name, $catalog->locations());
                } catch (CloudException) {
                    return; // Provider unreachable: the regex checks above are all we can do.
                }

                $location = (string) $this->input('location');

                if (! in_array($location, $locations, true)) {
                    $validator->errors()->add('location', 'Pick a location from the list.');
                } elseif ($type === null) {
                    $validator->errors()->add('server_type', 'Pick a server type from the list.');
                } elseif ($type->retiredIn($location)) {
                    $validator->errors()->add('server_type', "{$type->description} is no longer offered in {$location}. Pick another type.");
                } elseif (! $type->availableIn($location)) {
                    $validator->errors()->add('server_type', "{$type->description} isn't available in {$location}.");
                }

                // Every fallback must be a real location that sells the same type: the VPS
                // there gets the same RAM, so the start command and memory still fit.
                if ($type === null || $validator->errors()->has('fallback_locations')) {
                    return;
                }

                foreach ((array) $this->input('fallback_locations', []) as $fallback) {
                    $fallback = (string) $fallback;

                    if ($fallback === $location) {
                        continue;
                    }

                    if (! in_array($fallback, $locations, true)) {
                        $validator->errors()->add('fallback_locations', 'Pick fallback locations from the list.');

                        return;
                    }

                    if (! $type->availableIn($fallback)) {
                        $validator->errors()->add('fallback_locations', "{$type->description} isn't sold in {$fallback}: untick it or pick another type.");

                        return;
                    }
                }
            },
            function (Validator $validator): void {
                $server = $this->route('server');

                // The slug names the service and the folder on the VPS, so its stop would look for
                // the world in the wrong place (#6730).
                if ($server instanceof Server && $this->input('slug') !== $server->slug && $server->activeRun()->exists()) {
                    $validator->errors()->add('slug', self::slugInUse($server));
                }

                if ($this->startsOver() && $server instanceof Server) {
                    if ($server->activeRun()->exists()) {
                        $validator->errors()->add('start_over', "Stop {$server->name} first: its stop would save the old world again.");
                    }
                } elseif ($server instanceof Server && $server->updating_to !== null && $this->input('software') !== $server->software->value) {
                    $validator->errors()->add('software', "An update to {$server->updatingLabel()} is waiting. Cancel it before changing the software.");
                } elseif ($server instanceof Server && $server->versionIsLocked()
                    && Software::tryFrom((string) $this->input('software'))?->isPack() === true) {
                    // Its start would look for a launcher that was never installed (#6553).
                    $validator->errors()->add('software', "{$server->name} has a saved world, and a modpack is only installed on a server without one. Make a new server for the pack.");
                } elseif ($server instanceof Server && $server->packIsLocked()) {
                    $this->refuseAnotherPack($validator, $server);
                }
            },
            function (Validator $validator): void {
                $this->resolveInstall($validator);
            },
            function (Validator $validator): void {
                $server = $this->route('server');
                $this->config = ServerConfigForm::resolve($validator, $this->all(), $server instanceof Server && ! $this->startsOver() ? $server : null);
            },
        ];
    }

    /**
     * Starts use the saved folder, so another pack (or Vanilla, Paper, Fabric) picked here was
     * stored and never installed (#7095). Its own start command can run that folder.
     */
    private function refuseAnotherPack(Validator $validator, Server $server): void
    {
        $software = (string) $this->input('software');

        if ($software !== $server->software->value) {
            if ($software !== Software::Custom->value && $server->currentWorldArchive?->source === 'save') {
                $validator->errors()->add('software', "{$server->name} has a saved world with a modpack, so this would change nothing. Tick Start over to install something else with a new world.");
            }

            return;
        }

        $field = $software === Software::PackUrl->value ? 'pack_url' : 'modrinth_version_id';

        foreach (self::PACK_FIELDS as $key) {
            if ($this->input($key) !== $server->getAttribute($key) && str_starts_with($key, 'pack_') === ($field === 'pack_url')) {
                $validator->errors()->add($field, "{$server->name} has a saved world, so a change here would do nothing. Use Update below for a newer version of the pack, which keeps the world, or tick Start over for a new world.");

                return;
            }
        }
    }

    /**
     * Vanilla, Paper or Fabric (#5351): the version must be one its source lists, the Java it
     * needs one this app installs, and the memory flags follow the server type's RAM.
     */
    private function resolveInstall(Validator $validator): void
    {
        $software = Software::tryFrom((string) $this->input('software'));

        if ($software === null || ! $software->installs() || $validator->errors()->hasAny(['software', 'minecraft_version', 'server_type', 'location'])) {
            return;
        }

        if ($software->isPack()) {
            $this->resolvePack($validator, $software);

            return;
        }

        $version = (string) $this->input('minecraft_version');
        $server = $this->route('server');

        if ($server instanceof Server && ! $this->startsOver() && $server->versionIsLocked() && $software !== $server->software) {
            $this->resolveSoftwareChange($validator, $server, $software, $version);

            return;
        }

        $source = app(VersionSource::class);

        try {
            if (! in_array($version, $source->versions($software), true)) {
                $validator->errors()->add('minecraft_version', "{$software->label()} has no release {$version}. Pick a version from the list.");

                return;
            }

            $required = $source->javaFor($software, $version);
        } catch (VersionSourceException $e) {
            $validator->errors()->add('minecraft_version', "{$e->getMessage()} Try again in a minute.");

            return;
        }

        $java = Installer::javaFor($required);

        if ($java === null) {
            $validator->errors()->add('minecraft_version', "Minecraft {$version} needs Java {$required}, which this app can't install yet.");

            return;
        }

        $memory = $this->memoryGb($validator);

        if ($memory !== null) {
            $this->installSettings = ['java_version' => $java, 'start_command' => Installer::startCommand($software, $memory)];
        }
    }

    /**
     * Checked like any update; the saved server keeps its own software, version and Java, with
     * the memory of the type picked now.
     */
    private function resolveSoftwareChange(Validator $validator, Server $server, Software $software, string $version): void
    {
        // A waiting update or a pack was refused above, on the software field.
        if ($validator->errors()->has('software')) {
            return;
        }

        try {
            app(VersionUpdates::class)->check($server, $version, $software);
        } catch (UpdateRefused $e) {
            $validator->errors()->add('minecraft_version', $e->getMessage());

            return;
        }

        $memory = $this->memoryGb($validator);

        if ($memory === null) {
            return;
        }

        $this->softwareChange = ['software' => $software, 'version' => $version];
        $this->installSettings = [
            'software' => $server->software->value,
            'minecraft_version' => $server->minecraft_version,
            'java_version' => $server->java_version,
            'start_command' => Installer::startCommand($server->software, $memory),
        ];
    }

    /** The picked server type's RAM, or null with an error on the form. */
    private function memoryGb(Validator $validator): ?float
    {
        try {
            $type = app(ServerCatalog::class)->findType((string) $this->input('server_type'));
        } catch (CloudException $e) {
            $validator->errors()->add('server_type', "Couldn't read the server types to size Java's memory: {$e->getMessage()} Try again in a minute.");

            return null;
        }

        if ($type === null) {
            $validator->errors()->add('server_type', 'Pick a server type from the list.');

            return null;
        }

        return $type->memoryGb;
    }

    /**
     * A modpack (#5352): it starts with the mvm-launch.sh its install writes, and its memory
     * follows the server type's RAM. A Modrinth version must belong to the picked project and
     * name a Minecraft version this app knows, whose Java it then installs.
     */
    private function resolvePack(Validator $validator, Software $software): void
    {
        if ($validator->errors()->hasAny(['pack_url', 'pack_sha256', 'java_version', 'modrinth_project_id', 'modrinth_version_id'])) {
            return;
        }

        $memory = $this->memoryGb($validator);

        if ($memory === null) {
            return;
        }

        $settings = ['start_command' => Installer::PACK_START_COMMAND, 'heap_mb' => Installer::heapMb($memory)];

        if ($software === Software::Modrinth) {
            try {
                $modrinth = app(ModrinthSource::class);
                $version = $modrinth->version((string) $this->input('modrinth_version_id'));

                if ($version->projectId !== $this->input('modrinth_project_id')) {
                    $validator->errors()->add('modrinth_version_id', 'That version belongs to another modpack. Pick the version again.');

                    return;
                }

                $title = $modrinth->title($version->projectId);
                $required = app(VersionSource::class)->javaFor(Software::Vanilla, $version->minecraftVersion);
            } catch (ModrinthException $e) {
                $validator->errors()->add('modrinth_version_id', $e->getMessage().($e->permanent ? '' : ' Try again in a minute.'));

                return;
            } catch (VersionSourceException) {
                $validator->errors()->add('modrinth_version_id', "This version is for Minecraft {$version->minecraftVersion}, which this app can't install (1.17 on).");

                return;
            }

            $java = Installer::javaFor($required);

            if ($java === null) {
                $validator->errors()->add('modrinth_version_id', "Minecraft {$version->minecraftVersion} needs Java {$required}, which this app can't install yet.");

                return;
            }

            $settings += [
                'java_version' => $java,
                'minecraft_version' => $version->minecraftVersion,
                'modrinth_title' => mb_substr($title, 0, 200),
            ];
        }

        $this->installSettings = $settings;
    }
}
