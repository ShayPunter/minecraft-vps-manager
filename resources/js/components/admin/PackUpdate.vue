<script setup lang="ts">
import { Form, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import PackUpdateController from '@/actions/App/Http/Controllers/Admin/PackUpdateController';
import RollBack from '@/components/admin/RollBack.vue';
import UpdateProgress from '@/components/admin/UpdateProgress.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { PackUpdate, ServerRollback } from '@/types/servers';

// Safe modpack updates (#7095): a new server-pack link or a newer Modrinth version, installed
// under the saved world. App\Servers\PackUpdates decides what's allowed.

const props = defineProps<{
    slug: string;
    name: string;
    pack: PackUpdate;
    rollback: ServerRollback | null;
    javaVersion: number;
    javaVersions: number[];
    serverRunning: boolean;
}>();

const page = usePage();
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string | undefined>,
);

const isUrl = computed(() => props.pack.kind === 'pack_url');
const url = ref('');
const sha256 = ref('');
const java = ref(props.javaVersion);
const version = ref(props.pack.versions[0]?.id ?? '');

watch(
    () => props.pack.versions,
    (versions) => {
        if (!versions.some((v) => v.id === version.value)) {
            version.value = versions[0]?.id ?? '';
        }
    },
);
// It's installed now, so the next one starts from an empty field.
watch(
    () => props.pack.current,
    () => {
        url.value = '';
        sha256.value = '';
        java.value = props.javaVersion;
    },
);

// In the script, not a template attribute: vue-tsc misreads "https://" there.
const placeholder = 'https://…/ServerFiles.zip';
const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-sm shadow-xs focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none';
</script>

<template>
    <section class="space-y-4 border-t pt-6" data-test="pack-update">
        <Heading
            variant="small"
            title="Update"
            description="Installs a newer version of the same modpack and keeps the world. The old pack and world are kept, and nothing is saved unless the new version starts properly."
        />

        <p class="text-sm" data-test="update-current">On {{ pack.current }}.</p>
        <p
            v-if="pack.error"
            class="text-sm text-destructive"
            data-test="update-source-error"
        >
            {{ pack.error }}
        </p>

        <UpdateProgress :slug="slug" :progress="pack">
            <p
                v-if="!pack.has_world"
                class="text-sm text-muted-foreground"
                data-test="update-no-world"
            >
                No saved world yet, so there's nothing to update: pick the pack
                above and save.
            </p>
            <p
                v-else-if="!isUrl && pack.versions.length === 0"
                class="text-sm text-muted-foreground"
                data-test="update-none"
            >
                <template v-if="!pack.error">That's the newest one.</template>
            </p>
            <Form
                v-else
                v-bind="PackUpdateController.form(slug)"
                :options="{ preserveScroll: true }"
                class="space-y-4"
                v-slot="{ processing }"
            >
                <template v-if="isUrl">
                    <div class="grid gap-2">
                        <Label for="update_pack_url"
                            >Link to the new server pack</Label
                        >
                        <Input
                            id="update_pack_url"
                            v-model="url"
                            name="update_pack_url"
                            type="url"
                            :placeholder="placeholder"
                            required
                            autocomplete="off"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="update_pack_sha256"
                            >SHA-256 of the new zip (optional)</Label
                        >
                        <Input
                            id="update_pack_sha256"
                            v-model="sha256"
                            name="update_pack_sha256"
                            class="font-mono"
                            autocomplete="off"
                            spellcheck="false"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label for="update_java_version"
                            >Java for the new pack</Label
                        >
                        <select
                            id="update_java_version"
                            v-model="java"
                            name="update_java_version"
                            :class="selectClass"
                        >
                            <option
                                v-for="v in javaVersions"
                                :key="v"
                                :value="v"
                            >
                                Java {{ v }}
                            </option>
                        </select>
                    </div>
                </template>
                <div v-else class="grid gap-2">
                    <Label for="update_modrinth_version">Update to</Label>
                    <select
                        id="update_modrinth_version"
                        v-model="version"
                        name="update_modrinth_version"
                        :class="selectClass"
                    >
                        <option
                            v-for="(v, i) in pack.versions"
                            :key="v.id"
                            :value="v.id"
                        >
                            {{ v.label }}{{ i === 0 ? ' (latest)' : '' }}
                        </option>
                    </select>
                </div>

                <div class="space-y-2 text-sm" data-test="pack-update-notes">
                    <p class="font-medium">Before you update:</p>
                    <ul class="list-disc space-y-1 pl-5">
                        <li>
                            Kept: the world, server.properties, whitelist,
                            operators and bans. Everything else comes from the
                            new pack.
                        </li>
                        <li>
                            Blocks and items of a mod that isn't in the new pack
                            disappear from the world.
                        </li>
                        <li>Mods you added yourself are not brought over.</li>
                        <li>Players need the new version of the pack too.</li>
                        <li v-if="isUrl">
                            Use a newer version of the same pack. The app can't
                            tell from a link.
                        </li>
                    </ul>
                </div>
                <div
                    v-if="pack.lost.length > 0"
                    class="text-sm"
                    data-test="pack-update-lost"
                >
                    <p>
                        Changed in this app, and replaced by the new pack. Note
                        what you changed, so you can do it again:
                    </p>
                    <ul
                        class="max-h-48 list-disc overflow-y-auto pl-5 font-mono text-xs break-all"
                    >
                        <li v-for="path in pack.lost" :key="path">
                            {{ path }}
                        </li>
                    </ul>
                </div>
                <p class="text-sm text-muted-foreground">
                    The app only knows file manager changes made since December
                    27, 2026. Check for older ones yourself.
                </p>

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
                    join, and stops it once the world is saved. A big pack can
                    take half an hour.
                    <template v-if="serverRunning"
                        >Stop the server first for that.</template
                    >
                </p>
            </Form>
        </UpdateProgress>
        <InputError :message="errors.version" />

        <div
            v-if="pack.replaced.length > 0 && !pack.running"
            class="text-sm"
            data-test="pack-update-replaced"
        >
            <p>The last update replaced these files you had changed:</p>
            <ul
                class="max-h-48 list-disc overflow-y-auto pl-5 font-mono text-xs break-all"
            >
                <li v-for="path in pack.replaced" :key="path">{{ path }}</li>
            </ul>
        </div>

        <RollBack
            v-if="rollback && !pack.running"
            :slug="slug"
            :name="name"
            :rollback="rollback"
            :server-running="serverRunning"
        />
    </section>
</template>
