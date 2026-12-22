<script setup lang="ts">
import { Form, router, usePage } from '@inertiajs/vue3';
import { computed, onUnmounted, ref, watch } from 'vue';
import VersionUpdateController from '@/actions/App/Http/Controllers/Admin/VersionUpdateController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import type { ServerUpdate } from '@/types/servers';

// Safe version updates (#6115) of a server with a saved world: pick a version, run it on the
// next start or now, and roll back. App\Servers\VersionUpdates decides what's allowed.

const props = defineProps<{
    slug: string;
    name: string;
    software: string;
    update: ServerUpdate;
    serverRunning: boolean;
}>();

const page = usePage();
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string | undefined>,
);

// The newer versions, and for Paper a newer build of the one it has.
const choices = computed(() => {
    const list = props.update.versions.map((version, i) => ({
        value: version,
        label: i === 0 ? `${version} (latest)` : version,
    }));

    if (props.update.build_available) {
        list.push({
            value: props.update.current,
            label: `${props.update.current}, build ${props.update.newest_build}`,
        });
    }

    return list;
});
const picked = ref(choices.value[0]?.value ?? '');

watch(choices, (list) => {
    if (!list.some((choice) => choice.value === picked.value)) {
        picked.value = list[0]?.value ?? '';
    }
});

const available = computed(() => {
    if (props.update.latest) {
        return `Update available: ${props.update.latest}`;
    }

    return props.update.build_available
        ? `Update available: build ${props.update.newest_build}`
        : null;
});

const states: Record<string, string> = {
    waiting: 'creating the VPS',
    installing: 'putting the new version on the saved world and starting it',
    started: 'the new version runs; the next stop saves it',
};

// Fabric: which mods have a build for the picked version. Only a warning.
type ModStatus = 'ok' | 'replace' | 'none' | 'unknown';
type ModCheck = {
    checked?: boolean;
    mods?: { name: string; status: ModStatus }[];
    error?: string;
};
const modCheck = ref<ModCheck | null>(null);
const modTexts: { status: ModStatus; text: string }[] = [
    { status: 'none', text: 'No build for it on Modrinth' },
    {
        status: 'replace',
        text: 'Has a build for it, but the file on the server is for another version',
    },
    { status: 'unknown', text: 'Not on Modrinth, so check these yourself' },
];
const modGroups = computed(() =>
    modTexts
        .map((group) => ({
            ...group,
            names: (modCheck.value?.mods ?? [])
                .filter((mod) => mod.status === group.status)
                .map((mod) => mod.name),
        }))
        .filter((group) => group.names.length > 0),
);

async function checkMods(version: string): Promise<void> {
    modCheck.value = null;

    if (props.software !== 'fabric' || !version || !props.update.has_world) {
        return;
    }

    let result: ModCheck;

    try {
        const response = await fetch(
            VersionUpdateController.mods.url(props.slug, {
                query: { version },
            }),
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            },
        );
        result = response.ok
            ? ((await response.json()) as ModCheck)
            : { error: `The app answered ${response.status}.` };
    } catch {
        result = { error: "The app didn't answer." };
    }

    // Another version may have been picked meanwhile.
    if (version === picked.value) {
        modCheck.value = result;
    }
}

if (typeof window !== 'undefined') {
    watch(picked, (version) => void checkMods(version), { immediate: true });
}

// While an update runs, follow it.
let poll: number | undefined;

watch(
    () => props.update.running !== null,
    (running) => {
        window.clearInterval(poll);
        poll = undefined;

        if (running) {
            poll = window.setInterval(
                () => router.reload({ only: ['server', 'update', 'world'] }),
                5000,
            );
        }
    },
    { immediate: true },
);
onUnmounted(() => window.clearInterval(poll));

function formatDate(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString() : '';
}

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm shadow-xs focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';
</script>

<template>
    <section class="space-y-4 border-t pt-6" data-test="version-update">
        <Heading
            variant="small"
            title="Update"
            description="Puts a newer version on the saved world. The world from before is kept, and nothing is saved unless the new version starts properly."
        />

        <p class="text-sm" data-test="update-current">
            On {{ update.current
            }}<template v-if="update.current_build !== null"
                >, build {{ update.current_build }}</template
            >.
            <span
                v-if="available"
                class="ml-1 rounded bg-primary px-1.5 py-0.5 text-xs text-primary-foreground"
                data-test="update-available"
                >{{ available }}</span
            >
        </p>
        <p
            v-if="update.error"
            class="text-sm text-destructive"
            data-test="update-source-error"
        >
            {{ update.error }}
        </p>

        <p
            v-if="update.running"
            class="text-sm"
            role="status"
            data-test="update-running"
        >
            Updating to {{ update.running.to }}:
            {{ states[update.running.state] ?? update.running.state }}.
            <template v-if="update.running.maintenance"
                >Nobody can join, and it stops by itself.</template
            >
        </p>
        <template v-else>
            <p
                v-if="update.last"
                class="text-sm"
                :class="
                    update.last.state === 'failed'
                        ? 'text-destructive'
                        : 'text-muted-foreground'
                "
                data-test="update-last"
            >
                <template v-if="update.last.state === 'failed'"
                    >The update to {{ update.last.to }} ({{
                        formatDate(update.last.at)
                    }}) didn't work, so the version and world from before are
                    still in use. {{ update.last.error }}</template
                >
                <template v-else
                    >Last updated to {{ update.last.to }} on
                    {{ formatDate(update.last.at) }}.</template
                >
            </p>

            <Form
                v-if="update.queued"
                v-bind="VersionUpdateController.destroy.form(slug)"
                :options="{ preserveScroll: true }"
                class="flex flex-wrap items-center gap-3"
                v-slot="{ processing }"
            >
                <p class="text-sm" data-test="update-queued">
                    The next start updates it to {{ update.queued }}.
                </p>
                <Button
                    type="submit"
                    variant="outline"
                    size="sm"
                    :disabled="processing"
                    data-test="cancel-update"
                    >Cancel the update</Button
                >
            </Form>
            <p
                v-else-if="!update.has_world"
                class="text-sm text-muted-foreground"
                data-test="update-no-world"
            >
                No saved world yet, so there's nothing to update: pick the
                version above and save.
            </p>
            <p
                v-else-if="choices.length === 0 && !update.error"
                class="text-sm text-muted-foreground"
                data-test="update-none"
            >
                That's the newest one.
            </p>
            <Form
                v-else-if="choices.length > 0"
                v-bind="VersionUpdateController.store.form(slug)"
                :options="{ preserveScroll: true }"
                class="space-y-3"
                v-slot="{ processing }"
            >
                <div class="grid gap-2">
                    <Label for="update_version">Update to</Label>
                    <select
                        id="update_version"
                        name="version"
                        :class="selectClass"
                        @change="
                            picked = ($event.target as HTMLSelectElement).value
                        "
                    >
                        <option
                            v-for="choice in choices"
                            :key="choice.value"
                            :value="choice.value"
                            :selected="choice.value === picked"
                        >
                            {{ choice.label }}
                        </option>
                    </select>
                </div>
                <div
                    v-if="modCheck"
                    class="space-y-2 text-sm"
                    data-test="update-mods"
                >
                    <p v-if="modCheck.error" class="text-destructive">
                        The mods couldn't be checked: {{ modCheck.error }}
                    </p>
                    <p
                        v-else-if="!modCheck.checked"
                        class="text-muted-foreground"
                    >
                        The app doesn't know this server's mods yet: it lists
                        them the next time the server stops. Check yourself that
                        they have a build for {{ picked }}.
                    </p>
                    <template v-else-if="modGroups.length > 0">
                        <p>
                            The update leaves the mods as they are. These may
                            keep {{ picked }} from starting:
                        </p>
                        <div v-for="group in modGroups" :key="group.status">
                            <p class="font-medium">{{ group.text }}:</p>
                            <ul class="list-disc pl-5 break-all">
                                <li v-for="mod in group.names" :key="mod">
                                    {{ mod }}
                                </li>
                            </ul>
                        </div>
                    </template>
                    <p v-else class="text-muted-foreground">
                        Every mod's file is for {{ picked }}.
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button
                        type="submit"
                        name="when"
                        value="next"
                        variant="outline"
                        :disabled="processing"
                        data-test="update-next"
                        >Update on the next start</Button
                    >
                    <Button
                        type="submit"
                        name="when"
                        value="now"
                        variant="outline"
                        :disabled="processing || serverRunning"
                        data-test="update-now"
                        >Update now</Button
                    >
                </div>
                <p class="text-sm text-muted-foreground">
                    Update now starts it with its port closed, so nobody can
                    join, and stops it once the world is saved.
                    <template v-if="serverRunning"
                        >Stop the server first for that.</template
                    >
                </p>
            </Form>
            <InputError :message="errors.version" />

            <div v-if="update.rollback" class="space-y-2">
                <Dialog>
                    <DialogTrigger as-child>
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="serverRunning"
                            data-test="rollback"
                            >Roll back to before
                            {{ update.rollback.update_to }}</Button
                        >
                    </DialogTrigger>
                    <DialogContent>
                        <Form
                            v-bind="VersionUpdateController.rollback.form(slug)"
                            :options="{ preserveScroll: true }"
                            class="space-y-6"
                            v-slot="{ processing }"
                        >
                            <DialogHeader class="space-y-3">
                                <DialogTitle
                                    >Go back to
                                    {{ update.rollback.version }}?</DialogTitle
                                >
                                <DialogDescription>
                                    {{ name }} goes back to the world saved on
                                    {{ formatDate(update.rollback.saved_at) }}.
                                    Everything played since the update is lost.
                                </DialogDescription>
                            </DialogHeader>
                            <DialogFooter class="gap-2">
                                <DialogClose as-child>
                                    <Button variant="secondary">Cancel</Button>
                                </DialogClose>
                                <Button
                                    type="submit"
                                    variant="destructive"
                                    :disabled="processing"
                                    data-test="confirm-rollback"
                                    >Roll back</Button
                                >
                            </DialogFooter>
                        </Form>
                    </DialogContent>
                </Dialog>
                <p class="text-sm text-muted-foreground">
                    Back to {{ update.rollback.version }} and the world saved on
                    {{ formatDate(update.rollback.saved_at) }}. Play since the
                    update is lost.
                    <template v-if="serverRunning"
                        >Stop the server first.</template
                    >
                </p>
            </div>
            <InputError :message="errors.rollback" />
        </template>
    </section>
</template>
