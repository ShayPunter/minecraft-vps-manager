<script setup lang="ts">
import { computed, ref } from 'vue';
import ModrinthPicker from '@/components/admin/ModrinthPicker.vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type {
    BootTimeouts,
    GuestStartLimits,
    ServerCatalog,
    ServerDefinition,
    ServerTypeOption,
    SoftwareOptions,
    SoftwareValue,
    Visibility,
} from '@/types/servers';

const props = defineProps<{
    errors: Record<string, string | undefined>;
    catalog: ServerCatalog;
    javaVersions: number[];
    software: SoftwareOptions;
    dnsDomain?: string | null;
    wakerAddress?: string | null;
    server?: ServerDefinition;
    hasSavedWorld?: boolean;
    running?: boolean;
    guestStarts?: GuestStartLimits;
    bootTimeouts?: BootTimeouts;
    // The server page's side menu (one section at a time); the create page shows them all.
    section?: string;
}>();

function show(name: string): boolean {
    return props.section === undefined || props.section === name;
}

// What it runs (#5351). New servers default to Vanilla at the newest release, unless the
// version lists couldn't be loaded; existing servers keep what they have.
const chosen = ref<SoftwareValue>(
    props.server?.software ??
        ((props.software.versions.vanilla ?? []).length > 0
            ? 'vanilla'
            : 'custom'),
);
// Clear the files and install fresh (#6571): then nothing about the old world limits the choice.
const startOver = ref(false);
const keepsWorld = computed(() => props.hasSavedWorld && !startOver.value);

function toggleStartOver(on: boolean): void {
    startOver.value = on;
    // Back to a version the saved world can have.
    chooseSoftware(chosen.value);
}

// Other software on a saved world (#6553) is an update for the next start, never to an older
// version than the world's. App\Servers\VersionUpdates checks the same.
const softwareChange = computed(
    () =>
        !startOver.value &&
        props.server?.version_locked === true &&
        props.server.software !== chosen.value &&
        ['vanilla', 'paper', 'fabric'].includes(chosen.value),
);
const versionsHere = computed(() => {
    const all = props.software.versions[chosen.value] ?? [];
    const world = props.server?.minecraft_version;

    return softwareChange.value && world
        ? all.filter((version) => compareVersions(version, world) >= 0)
        : all;
});
const chosenLabel = computed(
    () =>
        props.software.options.find((o) => o.value === chosen.value)?.label ??
        '',
);

function compareVersions(a: string, b: string): number {
    const [left, right] = [a, b].map((v) => v.split('.').map(Number));

    for (let i = 0; i < Math.max(left.length, right.length); i++) {
        const diff = (left[i] ?? 0) - (right[i] ?? 0);

        if (diff !== 0) {
            return diff;
        }
    }

    return 0;
}

const minecraftVersion = ref(
    props.server?.minecraft_version ?? versionsHere.value[0] ?? '',
);
// Picked by a Minecraft version from a list (#5351); modpacks have their own fields (#5352).
const versioned = computed(() =>
    ['vanilla', 'paper', 'fabric'].includes(chosen.value),
);
const isPack = computed(
    () => chosen.value === 'pack_url' || chosen.value === 'modrinth',
);
// In the script, not a template attribute: vue-tsc 3.3.13 misreads "https://" there.
const packUrlPlaceholder = 'https://…/ServerFiles.zip';

// Once a stop has saved the world, only an update or a rollback moves its version (#6115).
const versionLocked = computed(
    () =>
        !startOver.value &&
        props.server?.version_locked === true &&
        props.server.software === chosen.value,
);

// A saved world already has its pack: only an update changes it (#7095).
const packLocked = computed(
    () =>
        !startOver.value &&
        props.server?.pack_locked === true &&
        props.server.software === chosen.value,
);

// What was picked or typed for each software stays while the page is open (#6762), so a look
// at another one doesn't lose it.
const pickedVersions: Partial<Record<SoftwareValue, string>> = {};
const packUrl = ref(props.server?.pack_url ?? '');
const packSha256 = ref(props.server?.pack_sha256 ?? '');
const startCommand = ref(props.server?.start_command ?? './run.sh');
const javaVersion = ref(props.server?.java_version ?? 21);

function pickVersion(version: string): void {
    minecraftVersion.value = version;
    pickedVersions[chosen.value] = version;
}

function chooseSoftware(value: SoftwareValue): void {
    chosen.value = value;
    const picked = pickedVersions[value];

    if (picked && versionsHere.value.includes(picked)) {
        minecraftVersion.value = picked;

        return;
    }

    if (!versionsHere.value.includes(minecraftVersion.value)) {
        minecraftVersion.value = versionsHere.value[0] ?? '';
    }

    // The smallest step: the world's own version, when the new software has it.
    if (
        softwareChange.value &&
        versionsHere.value.includes(props.server?.minecraft_version ?? '')
    ) {
        minecraftVersion.value = props.server?.minecraft_version ?? '';
    }
}

// The saved server's own command is only shown while the choice is still what it saved.
const savedInstallCommand = computed(() =>
    props.server &&
    props.server.software === chosen.value &&
    (versionLocked.value ||
        props.server.minecraft_version === minecraftVersion.value)
        ? props.server.start_command
        : null,
);

const subdomain = ref(props.server?.subdomain ?? '');
// Wake on join (#5620): a native checkbox, like the EULA box, so the form posts it as-is.
const wakeOnJoin = ref(props.server?.wake_on_join ?? false);

// Who sees it (#5462). Same wording as App\Enums\Visibility.
const visibility = ref<Visibility>(props.server?.visibility ?? 'private');
const visibilityOptions: {
    value: Visibility;
    label: string;
    description: string;
}[] = [
    {
        value: 'public',
        label: 'Public',
        description: 'Listed on the home page. Anyone can start it.',
    },
    {
        value: 'private',
        label: 'Private',
        description: 'Signed-in players see it on their dashboard.',
    },
    {
        value: 'link',
        label: 'Link only',
        description:
            'Only people with its share link see it, and they need no account. The link is shown here once you save.',
    },
];

// Guest-start limits (#5526), shown for servers guests can start (public, link only).
// Same rules as App\Servers\GuestStarts.
const guestStartsText = computed((): string | null => {
    const limits = props.guestStarts;

    if (!limits || visibility.value === 'private') {
        return null;
    }

    if (limits.per_day === 0) {
        return "Guests can't start it: only signed-in players can (MVM_GUEST_STARTS_PER_DAY is 0).";
    }

    if (limits.free_slots >= limits.max_running) {
        return `Guests can't start it: all ${limits.max_running} server slots are kept for signed-in players (MVM_GUEST_FREE_SLOTS).`;
    }

    const times = limits.per_day === 1 ? 'once' : `${limits.per_day} times`;
    const today =
        limits.used_today === null ? '' : ` (${limits.used_today} today)`;
    const slots =
        limits.free_slots === 0
            ? 'whenever a server slot is free'
            : `only while ${limits.free_slots} of the ${limits.max_running} server slots stay free for signed-in players`;

    return `Guests who aren't signed in can start it ${times} a day${today}, and ${slots}. Signed-in players aren't limited.`;
});

// Join limits (#7200). Same rules as App\Servers\JoinStarts.
const joinStartsText = computed((): string => {
    const limits = props.guestStarts;

    if (!limits) {
        return '';
    }

    if (limits.joins_per_day === 0) {
        return "Joining can't start it: MVM_JOIN_STARTS_PER_DAY is 0.";
    }

    if (limits.free_slots >= limits.max_running) {
        return `Joining can't start it: all ${limits.max_running} server slots are kept for signed-in players (MVM_GUEST_FREE_SLOTS).`;
    }

    const times =
        limits.joins_per_day === 1 ? 'once' : `${limits.joins_per_day} times`;
    const today =
        limits.joins_today === null ? '' : ` (${limits.joins_today} today)`;
    const slots =
        limits.free_slots === 0
            ? 'whenever a server slot is free'
            : `only while ${limits.free_slots} of the ${limits.max_running} server slots stay free for signed-in players`;

    return `Joins can start it ${times} a day${today}, and ${slots}.`;
});

// In the script, not a template attribute: vue-tsc 3.3.13 misreads "https://" there.
const eulaUrl = 'https://aka.ms/MinecraftEULA';

// Everything the app installs itself needs it before the first start (#6749): Start refuses
// without it, as App\Models\Server::needsEula() does.
const eula = ref(!!props.server?.eula_accepted_at);
const eulaMissing = computed(
    () => !eula.value && chosen.value !== 'custom' && !keepsWorld.value,
);

const eulaAcceptedOn = computed(() =>
    props.server?.eula_accepted_at
        ? new Date(props.server.eula_accepted_at).toLocaleDateString()
        : null,
);

// In the script, not the template: vue-tsc 3.3.13 misreports templates with https:// attributes.
const iconPlaceholder = 'https://…';

const selectClass =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none dark:bg-input/30';

const location = ref(
    props.server?.location ??
        props.catalog.defaults.location ??
        props.catalog.locations[0]?.name ??
        '',
);
const serverType =
    props.server?.server_type ?? props.catalog.defaults.server_type ?? '';
// What the Server type list shows now, so the fallbacks can say where it isn't sold.
const chosenType = ref(serverType);

// Only types that can be ordered in the chosen location, grouped by the provider's
// category, cheapest first; groups ordered by their cheapest type (#5321).
const groupsHere = computed(() => {
    const here = props.catalog.types
        .filter((type) => location.value in type.prices)
        .sort(
            (a, b) =>
                a.prices[location.value].sort - b.prices[location.value].sort,
        );
    const groups = new Map<string, ServerTypeOption[]>();

    for (const type of here) {
        groups.set(type.group, [...(groups.get(type.group) ?? []), type]);
    }

    return [...groups].map(([name, types]) => ({ name, types }));
});

// An existing server whose type has since been retired here keeps it until edited.
const currentTypeRetired = computed(
    () =>
        props.server !== undefined &&
        serverType !== '' &&
        props.catalog.types.length > 0 &&
        !groupsHere.value.some((group) =>
            group.types.some((type) => type.name === serverType),
        ),
);

// The type the list has selected: the chosen one if it's offered here, else the saved or
// default one, else the cheapest. The choice is remembered, so going back to a location that
// sells it brings it back.
const typeHere = computed({
    get: (): string => {
        const all = groupsHere.value
            .flatMap((group) => group.types)
            .map((type) => type.name);

        if (currentTypeRetired.value) {
            all.push(serverType);
        }

        return (
            [chosenType.value, serverType].find((name) => all.includes(name)) ??
            all[0] ??
            chosenType.value
        );
    },
    set: (name: string) => (chosenType.value = name),
});
const priceHere = computed(
    () =>
        props.catalog.types.find((type) => type.name === typeHere.value)
            ?.prices[location.value],
);

function typeLabel(name: string): string {
    return (
        props.catalog.types
            .find((type) => type.name === name)
            ?.label.split(' · ')[0] ?? name
    );
}

// The location changed the type (#6762): say so, or the wrong size slips through.
const typeSwap = computed((): string | null =>
    props.catalog.types.length === 0 || typeHere.value === chosenType.value
        ? null
        : `${typeLabel(chosenType.value)} isn't sold in ${locationLabel.value.split(',')[0]}. Now ${typeLabel(typeHere.value)}.`,
);

// Fallback locations (Shay, Nov 29): every other location, in the provider's order, and
// whether the selected type is sold there. Ticked ones are tried in this order.
const fallbacks = ref<string[]>(props.server?.fallback_locations ?? []);
const fallbackOptions = computed(() => {
    const type = props.catalog.types.find((t) => t.name === typeHere.value);

    return props.catalog.locations
        .filter((option) => option.name !== location.value)
        .map((option) => ({
            ...option,
            sold: type === undefined || option.name in type.prices,
        }));
});
const locationLabel = computed(
    () =>
        props.catalog.locations.find((option) => option.name === location.value)
            ?.label ?? location.value,
);

function toggleFallback(name: string, on: boolean): void {
    fallbacks.value = on
        ? [...fallbacks.value.filter((n) => n !== name), name]
        : fallbacks.value.filter((n) => n !== name);
}
</script>

<template>
    <div v-show="show('general')" class="space-y-6" data-section="general">
        <div class="grid gap-2">
            <Label for="name">Name</Label>
            <Input
                id="name"
                name="name"
                :default-value="server?.name ?? ''"
                required
                autocomplete="off"
            />
            <InputError :message="errors.name" />
        </div>

        <div class="grid gap-2">
            <Label for="slug">Slug</Label>
            <Input
                id="slug"
                name="slug"
                :default-value="server?.slug ?? ''"
                required
                autocomplete="off"
                placeholder="all-the-mods-9"
                :readonly="running"
                :class="running && 'bg-muted text-muted-foreground'"
                aria-describedby="slug-help"
            />
            <p
                v-if="running"
                id="slug-help"
                class="text-sm text-muted-foreground"
                data-test="slug-locked"
            >
                Can't change while the server is running. Stop it first.
            </p>
            <p v-else id="slug-help" class="text-sm text-muted-foreground">
                Lowercase letters, digits and dashes. Names the VPS and its
                service.
            </p>
            <InputError :message="errors.slug" />
        </div>

        <div class="grid gap-2">
            <Label for="description">Description</Label>
            <Input
                id="description"
                name="description"
                :default-value="server?.description ?? ''"
                autocomplete="off"
            />
            <InputError :message="errors.description" />
        </div>

        <div class="grid gap-2">
            <Label for="visibility">Visibility</Label>
            <select
                id="visibility"
                name="visibility"
                :class="selectClass"
                @change="
                    visibility = ($event.target as HTMLSelectElement)
                        .value as Visibility
                "
            >
                <option
                    v-for="option in visibilityOptions"
                    :key="option.value"
                    :value="option.value"
                    :selected="option.value === visibility"
                >
                    {{ option.label }}
                </option>
            </select>
            <p
                class="text-sm text-muted-foreground"
                data-test="visibility-help"
            >
                {{
                    visibilityOptions.find((o) => o.value === visibility)
                        ?.description
                }}
            </p>
            <p
                v-if="server?.visibility === 'link' && visibility !== 'link'"
                class="text-sm text-amber-700 dark:text-amber-400"
                role="status"
                data-test="share-link-ends"
            >
                Its share link stops working when you save. Link only later
                makes a new one.
            </p>
            <p
                v-if="guestStartsText"
                class="text-sm text-muted-foreground"
                data-test="guest-starts"
            >
                {{ guestStartsText }}
            </p>
            <InputError :message="errors.visibility" />
        </div>

        <div class="grid gap-2">
            <Label for="icon_url">Icon URL</Label>
            <Input
                id="icon_url"
                name="icon_url"
                type="url"
                :default-value="server?.icon_url ?? ''"
                :placeholder="iconPlaceholder"
                autocomplete="off"
            />
            <InputError :message="errors.icon_url" />
        </div>
    </div>

    <div v-show="show('machine')" class="space-y-6" data-section="machine">
        <p
            v-if="catalog.error"
            class="text-sm text-destructive"
            data-test="catalog-error"
        >
            {{ catalog.error }} Type the Hetzner names by hand.
        </p>

        <div class="grid gap-2">
            <Label for="location">Location</Label>
            <!-- :selected on the options, not :value on the select: Vue sets the value before the options exist. -->
            <select
                v-if="catalog.locations.length > 0"
                id="location"
                name="location"
                :class="selectClass"
                @change="location = ($event.target as HTMLSelectElement).value"
            >
                <option
                    v-for="option in catalog.locations"
                    :key="option.name"
                    :value="option.name"
                    :selected="option.name === location"
                >
                    {{ option.label }}
                </option>
            </select>
            <Input
                v-else
                id="location"
                name="location"
                :default-value="location"
                required
            />
            <InputError :message="errors.location" />
        </div>

        <fieldset
            v-if="fallbackOptions.length > 0"
            class="grid gap-2"
            data-test="fallback-locations"
        >
            <legend class="mb-2 text-sm leading-none font-medium">
                If {{ locationLabel }} has no room, try
            </legend>
            <div
                v-for="option in fallbackOptions"
                :key="option.name"
                class="flex items-center gap-2"
            >
                <input
                    :id="`fallback-${option.name}`"
                    type="checkbox"
                    name="fallback_locations[]"
                    :value="option.name"
                    :checked="option.sold && fallbacks.includes(option.name)"
                    :disabled="!option.sold"
                    class="size-4"
                    @change="
                        toggleFallback(
                            option.name,
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />
                <Label :for="`fallback-${option.name}`">
                    {{ option.label }}
                    <span
                        v-if="!option.sold"
                        class="font-normal text-muted-foreground"
                        >({{ typeHere }} isn't sold there)</span
                    >
                </Label>
            </div>
            <p class="text-sm text-muted-foreground">
                Hetzner sometimes runs out of a server type in one location. The
                start then tries these, top to bottom, with the same type.
                Prices can differ.
            </p>
            <InputError :message="errors.fallback_locations" />
        </fieldset>
        <!-- The provider's list didn't load: keep the saved fallbacks as they are. -->
        <template v-else-if="catalog.locations.length === 0">
            <input
                v-for="name in fallbacks"
                :key="name"
                type="hidden"
                name="fallback_locations[]"
                :value="name"
            />
        </template>

        <div class="grid gap-2">
            <Label for="server_type">Server type</Label>
            <select
                v-if="catalog.types.length > 0"
                id="server_type"
                v-model="typeHere"
                name="server_type"
                :class="selectClass"
            >
                <option v-if="currentTypeRetired" :value="serverType">
                    {{ serverType }} (can't be ordered here)
                </option>
                <optgroup
                    v-for="group in groupsHere"
                    :key="group.name"
                    :label="group.name"
                >
                    <option
                        v-for="option in group.types"
                        :key="option.name"
                        :value="option.name"
                    >
                        {{ option.label }} ·
                        {{ option.prices[location].hourly }} ·
                        {{ option.prices[location].monthly }}
                    </option>
                </optgroup>
            </select>
            <Input
                v-else
                id="server_type"
                name="server_type"
                :default-value="serverType"
                required
            />
            <p
                v-if="currentTypeRetired && typeHere === serverType"
                class="text-sm text-destructive"
                data-test="type-retired"
            >
                {{ serverType }} can't be ordered in this location any more.
                Pick another type before saving.
            </p>
            <div class="grid gap-2 text-sm" role="status">
                <p
                    v-if="typeSwap"
                    class="text-amber-700 dark:text-amber-400"
                    data-test="type-swap"
                >
                    {{ typeSwap }}
                </p>
                <p class="text-muted-foreground" data-test="type-price">
                    <template v-if="priceHere"
                        >{{ priceHere.hourly }} or {{ priceHere.monthly }},
                        including VAT.
                    </template>
                    Billed by the hour, only while the server runs.
                </p>
            </div>
            <InputError :message="errors.server_type" />
        </div>

        <div class="grid gap-2">
            <Label for="idle_minutes"
                >Stop after (minutes with nobody on)</Label
            >
            <Input
                id="idle_minutes"
                name="idle_minutes"
                type="number"
                min="5"
                max="240"
                :default-value="server?.idle_minutes ?? 15"
                required
            />
            <p class="text-sm text-muted-foreground">
                The world is saved, then the VPS is deleted. Time before
                Minecraft is up doesn't count.
            </p>
            <InputError :message="errors.idle_minutes" />
        </div>

        <div class="grid gap-2">
            <Label for="max_uptime_hours"
                >Stop after a maximum uptime (hours)</Label
            >
            <Input
                id="max_uptime_hours"
                name="max_uptime_hours"
                type="number"
                min="1"
                max="720"
                :default-value="server?.max_uptime_hours ?? ''"
                placeholder="No limit"
                aria-describedby="max-uptime-help"
                data-test="max-uptime"
            />
            <p id="max-uptime-help" class="text-sm text-muted-foreground">
                It's saved and stopped this long after it came online, also with
                players on. Admins get an alert an hour before. Leave it empty
                for no limit.
            </p>
            <InputError :message="errors.max_uptime_hours" />
        </div>

        <div class="grid gap-2">
            <Label for="extra_ports">Extra open ports</Label>
            <Input
                id="extra_ports"
                name="extra_ports"
                maxlength="200"
                :default-value="server?.extra_ports ?? ''"
                placeholder="24454/udp, 8123/tcp"
                aria-describedby="extra-ports-help"
                data-test="extra-ports"
            />
            <p id="extra-ports-help" class="text-sm text-muted-foreground">
                The VPS's firewall lets players in on Minecraft's own port only.
                Add a port here for a mod that needs one, like voice chat or a
                web map. A change counts from the next start.
            </p>
            <InputError :message="errors.extra_ports" />
        </div>

        <div class="grid gap-2">
            <Label for="boot_timeout_minutes"
                >Give up on a start after (minutes)</Label
            >
            <Input
                id="boot_timeout_minutes"
                name="boot_timeout_minutes"
                type="number"
                min="10"
                :max="bootTimeouts?.max ?? 180"
                :default-value="server?.boot_timeout_minutes ?? ''"
                :placeholder="
                    String(
                        bootTimeouts?.server_default ??
                            bootTimeouts?.default ??
                            20,
                    )
                "
                data-test="boot-timeout"
            />
            <p
                class="text-sm text-muted-foreground"
                data-test="boot-timeout-help"
            >
                If it isn't online by then, the VPS is deleted. Leave it empty
                for {{ bootTimeouts?.default ?? 20 }} minutes, or
                {{ bootTimeouts?.pack_install ?? 60 }} for a modpack's first
                install, plus {{ bootTimeouts?.per_gb ?? 2 }} for every GB of
                saved world.
                <template
                    v-if="
                        bootTimeouts?.server_default != null &&
                        bootTimeouts.server_default !== bootTimeouts.default
                    "
                >
                    For this server that's
                    {{ bootTimeouts.server_default }} minutes now.
                </template>
            </p>
            <InputError :message="errors.boot_timeout_minutes" />
        </div>
    </div>

    <div v-show="show('software')" class="space-y-6" data-section="software">
        <div class="grid gap-2">
            <Label for="software">Software</Label>
            <select
                id="software"
                name="software"
                :class="selectClass"
                @change="
                    chooseSoftware(
                        ($event.target as HTMLSelectElement)
                            .value as SoftwareValue,
                    )
                "
            >
                <option
                    v-for="option in props.software.options"
                    :key="option.value"
                    :value="option.value"
                    :selected="option.value === chosen"
                >
                    {{ option.label }}
                </option>
            </select>
            <p
                v-if="props.software.error"
                class="text-sm text-destructive"
                data-test="software-error"
            >
                {{ props.software.error }} Vanilla, Paper and Fabric need it;
                modpacks and your own start command still work.
            </p>
            <InputError :message="errors.software" />
        </div>

        <div
            v-if="hasSavedWorld"
            class="grid gap-2"
            data-test="start-over-section"
        >
            <div class="flex items-center gap-2">
                <input
                    id="start_over"
                    type="checkbox"
                    name="start_over"
                    value="1"
                    class="size-4"
                    :checked="startOver"
                    :disabled="running"
                    @change="
                        toggleStartOver(
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                />
                <Label for="start_over"
                    >Start over: clear the files and install fresh</Label
                >
            </div>
            <p
                class="text-sm text-muted-foreground"
                data-test="start-over-hint"
            >
                <template v-if="startOver">
                    The next start installs the software picked here in an empty
                    folder and makes a <strong>new world</strong>. Any version
                    works, older ones too. The old world is kept, and you can
                    roll back to it. The server.properties and Players sections
                    stay as they are. Start files and changes waiting in the
                    file manager are dropped.
                </template>
                <template v-else-if="running">Stop the server first.</template>
                <template v-else>
                    For other software, or an older version, with a new world.
                </template>
            </p>
            <InputError :message="errors.start_over" />
        </div>

        <div v-if="versioned" class="grid gap-2">
            <Label for="minecraft_version">Minecraft version</Label>
            <Input
                v-if="versionLocked"
                id="minecraft_version"
                :model-value="server?.minecraft_version ?? ''"
                disabled
            />
            <select
                v-else-if="versionsHere.length > 0"
                id="minecraft_version"
                name="minecraft_version"
                :class="selectClass"
                @change="
                    pickVersion(($event.target as HTMLSelectElement).value)
                "
            >
                <option
                    v-for="(version, i) in versionsHere"
                    :key="version"
                    :value="version"
                    :selected="version === minecraftVersion"
                >
                    {{ version }}{{ i === 0 ? ' (latest)' : '' }}
                </option>
            </select>
            <p
                v-else-if="softwareChange && !props.software.error"
                class="text-sm text-destructive"
                data-test="no-version-for-world"
            >
                {{ chosenLabel }} has no release for
                {{ server?.minecraft_version }} or newer yet, so it can't take
                over this world.
            </p>
            <Input
                v-else
                id="minecraft_version"
                v-model="minecraftVersion"
                name="minecraft_version"
                required
                autocomplete="off"
            />
            <p class="text-sm text-muted-foreground" data-test="install-hint">
                <template v-if="versionLocked">
                    The version of its saved world. Use Update below to move it.
                </template>
                <template v-else-if="softwareChange">
                    The next start puts {{ chosenLabel }} on the saved world.
                    The world from before is kept, and nothing is saved unless
                    it starts properly. The world is on
                    {{ server?.minecraft_version }}, and Minecraft can't open a
                    world in an older version, so older ones aren't listed.
                    Plugins and mods stay in the folder, but only run on the
                    software they were made for.
                </template>
                <template v-else-if="keepsWorld">
                    This server has a saved world, so starts use that. Set the
                    version that world was made with: changing it here doesn't
                    reinstall anything.
                </template>
                <template v-else>
                    The first start installs it (the jar is checked against the
                    hash its source publishes) and the first stop saves the
                    whole folder, so later starts don't reinstall.
                </template>
                Java and the memory flags follow the version and the server
                type<template v-if="savedInstallCommand"
                    >:
                    <span class="font-mono" data-test="install-command">{{
                        savedInstallCommand
                    }}</span></template
                >.
            </p>
            <InputError :message="errors.minecraft_version" />
        </div>

        <div v-if="chosen === 'pack_url'" class="grid gap-2">
            <Label for="pack_url">Server pack URL</Label>
            <Input
                v-if="packLocked"
                id="pack_url"
                :model-value="server?.pack_url ?? ''"
                disabled
            />
            <Input
                v-else
                id="pack_url"
                name="pack_url"
                type="url"
                v-model="packUrl"
                :placeholder="packUrlPlaceholder"
                required
                autocomplete="off"
            />
            <p v-if="!packLocked" class="text-sm text-muted-foreground">
                The download link of the pack's server files zip (on CurseForge:
                the pack's Files tab → Server Pack). A Forge or NeoForge version
                is installed on the first start, from the loader's own site.
            </p>
            <InputError :message="errors.pack_url" />
        </div>
        <div v-if="chosen === 'pack_url'" class="grid gap-2">
            <Label for="pack_sha256">SHA-256 of the zip (optional)</Label>
            <Input
                v-if="packLocked"
                id="pack_sha256"
                :model-value="server?.pack_sha256 ?? ''"
                disabled
            />
            <Input
                v-else
                id="pack_sha256"
                name="pack_sha256"
                v-model="packSha256"
                class="font-mono"
                autocomplete="off"
                spellcheck="false"
            />
            <p v-if="!packLocked" class="text-sm text-muted-foreground">
                When the pack's page shows one: a zip that isn't exactly that
                file is not installed.
            </p>
            <InputError :message="errors.pack_sha256" />
        </div>

        <div v-if="chosen === 'modrinth' && packLocked" class="grid gap-2">
            <Label for="modrinth_locked">Modrinth modpack</Label>
            <Input
                id="modrinth_locked"
                :model-value="server?.modrinth_title ?? ''"
                disabled
            />
            <InputError :message="errors.modrinth_version_id" />
        </div>
        <KeepAlive>
            <ModrinthPicker
                v-if="chosen === 'modrinth' && !packLocked"
                :project-id="server?.modrinth_project_id"
                :version-id="server?.modrinth_version_id"
                :title="server?.modrinth_title"
                :errors="errors"
                :select-class="selectClass"
            />
        </KeepAlive>

        <p
            v-if="isPack"
            class="text-sm text-muted-foreground"
            data-test="pack-hint"
        >
            <template v-if="packLocked">
                This server has a saved world, so starts use that. Use Update
                below for a newer version of the pack.
            </template>
            <template v-else-if="keepsWorld">
                This server has a saved world, so starts use that and the pack
                isn't installed.
            </template>
            <template v-else>
                The first start installs the pack and its loader, and the first
                stop saves the whole folder, so later starts don't reinstall.
            </template>
            It starts Java directly (never the pack's own restart script), with
            memory from the server type<template
                v-if="server?.heap_mb && server.software === chosen"
                >: {{ server.heap_mb }} MB</template
            >. The run's log warns if the pack asks for more.
        </p>

        <div v-if="chosen === 'custom'" class="grid gap-2">
            <Label for="start_command">Start command</Label>
            <Input
                id="start_command"
                name="start_command"
                v-model="startCommand"
                required
                autocomplete="off"
                class="font-mono"
            />
            <p class="text-sm text-muted-foreground">
                Runs in the server's folder on the VPS.
            </p>
            <InputError :message="errors.start_command" />
        </div>

        <div
            v-if="chosen === 'custom' || chosen === 'pack_url'"
            class="grid gap-2"
        >
            <Label for="java_version">Java version</Label>
            <select
                id="java_version"
                v-model="javaVersion"
                name="java_version"
                :class="selectClass"
            >
                <option
                    v-for="version in javaVersions"
                    :key="version"
                    :value="version"
                >
                    Java {{ version }}
                </option>
            </select>
            <InputError :message="errors.java_version" />
        </div>

        <div class="grid gap-2">
            <div class="flex items-center gap-2">
                <input
                    id="eula"
                    v-model="eula"
                    type="checkbox"
                    name="eula"
                    value="1"
                    :aria-describedby="eulaMissing ? 'eula-missing' : undefined"
                    class="size-4"
                />
                <Label for="eula"
                    >I accept the Minecraft EULA for this server</Label
                >
            </div>
            <p
                v-if="eulaMissing"
                id="eula-missing"
                class="text-sm text-amber-700 dark:text-amber-400"
                data-test="eula-missing"
            >
                Needed before the first start: until you tick this, the server
                can be saved but not started.
            </p>
            <p class="text-sm text-muted-foreground" data-test="eula-hint">
                Minecraft won't start until its EULA is accepted. Ticked, every
                start writes eula.txt with eula=true. Read it at
                <a
                    :href="eulaUrl"
                    target="_blank"
                    rel="noopener"
                    class="underline"
                    >{{ eulaUrl }}</a>.
                <template v-if="server?.eula_accepted_at"
                    >Accepted by
                    {{ server.eula_accepted_by ?? 'a deleted user' }} on
                    {{ eulaAcceptedOn }}.</template
                >
            </p>
            <InputError :message="errors.eula" />
        </div>
    </div>

    <div v-show="show('address')" class="space-y-6" data-section="address">
        <div class="grid gap-2">
            <Label for="subdomain">Subdomain (optional)</Label>
            <div class="flex items-center gap-2">
                <Input
                    id="subdomain"
                    v-model="subdomain"
                    name="subdomain"
                    placeholder="atm9"
                    autocomplete="off"
                />
                <span
                    v-if="dnsDomain"
                    class="text-sm whitespace-nowrap text-muted-foreground"
                    >.{{ dnsDomain }}</span
                >
            </div>
            <p class="text-sm text-muted-foreground" data-test="subdomain-hint">
                <template v-if="dnsDomain && subdomain">
                    Players join with
                    <span class="font-mono"
                        >{{ subdomain.trim().toLowerCase() }}.{{
                            dnsDomain
                        }}</span
                    >
                    while it runs.
                </template>
                <template v-else-if="dnsDomain">
                    A name that points at the VPS while the server runs.
                </template>
                <template v-else>
                    Set up Admin → DNS to give servers a name instead of an IP.
                </template>
            </p>
            <InputError :message="errors.subdomain" />
        </div>

        <div v-if="dnsDomain" class="grid gap-2">
            <div class="flex items-center gap-2">
                <input
                    id="wake_on_join"
                    v-model="wakeOnJoin"
                    type="checkbox"
                    name="wake_on_join"
                    value="1"
                    class="size-4"
                />
                <Label for="wake_on_join">Wake on join</Label>
            </div>
            <p
                class="text-sm text-muted-foreground"
                data-test="wake-on-join-hint"
            >
                While it's stopped, its name points at the waker: the Minecraft
                server list shows it as asleep, and joining starts it. Anyone
                who knows the name can start it this way, unless its whitelist
                is on: then only the names on it can. {{ joinStartsText }}
                <template v-if="visibility !== 'public'"
                    >The list shows it as "Private server", without its name or
                    IP address.</template
                >
                <template v-if="!wakerAddress"
                    ><strong
                        >Set the waker address in Admin → DNS first, or nothing
                        answers the name while it's stopped.</strong
                    ></template
                >
            </p>
            <InputError :message="errors.wake_on_join" />
        </div>
    </div>
</template>
