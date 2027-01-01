<script setup lang="ts">
import { Form, Head, Link, router, usePage } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import {
    computed,
    defineAsyncComponent,
    nextTick,
    onMounted,
    onUnmounted,
    ref,
    watch,
} from 'vue';
import { useDirectUpload } from '@/composables/useDirectUpload';
import { rememberAddress, useLeaveGuard } from '@/composables/useLeaveGuard';
import { useUnsavedForm } from '@/composables/useUnsavedForm';
import ServerController from '@/actions/App/Http/Controllers/Admin/ServerController';
import WorldArchiveController from '@/actions/App/Http/Controllers/Admin/WorldArchiveController';
import CopyAddress from '@/components/CopyAddress.vue';
import InputError from '@/components/InputError.vue';
import DeleteWorld from '@/components/admin/DeleteWorld.vue';
import PackUpdate from '@/components/admin/PackUpdate.vue';
import RollBack from '@/components/admin/RollBack.vue';
import ReplaceWorld from '@/components/admin/ReplaceWorld.vue';
import ServerConfigFields from '@/components/admin/ServerConfigFields.vue';
import ServerFields from '@/components/admin/ServerFields.vue';
import UseWorld from '@/components/admin/UseWorld.vue';
import VersionUpdate from '@/components/admin/VersionUpdate.vue';
import Heading from '@/components/Heading.vue';
import LeaveDialog from '@/components/LeaveDialog.vue';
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
import { focusFirstError, problemCount } from '@/lib/formErrors';
import { onPopState } from '@/lib/popState';
import { formatSize } from '@/lib/utils';
import { edit, index, log as serverLog } from '@/routes/admin/servers';
import { edit as worldStorage } from '@/routes/admin/world-storage';
import type {
    BootTimeouts,
    GuestStartLimits,
    ServerCatalog,
    ServerConfig,
    ServerDefinition,
    PackUpdate as PackUpdateProps,
    ServerRollback,
    ServerUpdate,
    SoftwareOptions,
} from '@/types/servers';

// Its own chunk (#6116): it's only fetched when its section is opened.
const FileManager = defineAsyncComponent(
    () => import('@/components/admin/FileManager.vue'),
);

const props = defineProps<{
    server: ServerDefinition;
    catalog: ServerCatalog;
    javaVersions: number[];
    software: SoftwareOptions;
    config: ServerConfig;
    guestStarts: GuestStartLimits;
    bootTimeouts: BootTimeouts;
    dnsDomain: string | null;
    wakerAddress: string | null;
    // Version updates (#6115); null for a custom server or a modpack.
    update: ServerUpdate | null;
    // A modpack's (#7095), else null.
    packUpdate: PackUpdateProps | null;
    // The world from before starting over (#6571), for those servers too.
    rollback: ServerRollback | null;
    world: {
        archives: {
            id: number;
            file_name: string;
            size: number;
            sha256: string | null;
            checked: boolean;
            source: 'upload' | 'save' | 'import';
            uploaded_by: string | null;
            created_at: string | null;
            current: boolean;
            // The world from before the update to this version (#6115).
            pinned_for: string | null;
            start_over: boolean;
            // Kept because another world took its place (#6731).
            replaced: boolean;
            // null = not known.
            has_level: boolean | null;
            software: string | null;
        }[];
        storageProblem: string | null;
        running: boolean;
        // How many file manager changes wait for the next start (#6116).
        fileChanges: number;
        uploadMaxMb: number;
        // What a browser upload can carry through Cloudflare (#6092 follow-up).
        browserUploadMaxMb: number;
        fileDownloadMaxMb: number;
        direct: { maxGb: number } | null;
        keep: number;
    };
    // The import folder (#6092): only sent on "Look for files".
    imports?: {
        folder: string | null;
        files: {
            name: string;
            size: number;
            modified_at: string | null;
            usable: boolean;
        }[];
        error: string | null;
    };
    // An import from a link (#6094), from the cache.
    linkImport: {
        state: 'queued' | 'downloading' | 'done' | 'failed';
        host: string;
        bytes: number;
        total: number | null;
        error: string | null;
        file_name: string | null;
    } | null;
    linkMaxGb: number;
}>();

// The page is split into sections with a side menu, one shown at a time (like Settings).
// The form sections all belong to the one server form, so Save keeps every field; the
// hidden ones are only hidden (v-show). The open section is kept in the URL hash and,
// for this server, in sessionStorage, so a save or an upload (a full Inertia visit back to
// this page) comes back to it.
type SectionKey =
    | 'general'
    | 'machine'
    | 'software'
    | 'address'
    | 'properties'
    | 'players'
    | 'files'
    | 'manager'
    | 'world';

const FROM_NEXT_START = 'Changes apply from the next start.';

const sections: {
    key: SectionKey;
    title: string;
    description: string;
    // When a saved change counts (#6750): App\Servers\SavedSettings says the same on saving.
    applies?: string;
}[] = [
    {
        key: 'general',
        title: 'General',
        description: 'Name, who can see it, and its share link.',
        applies: "Changes apply at once, also while it's running.",
    },
    {
        key: 'machine',
        title: 'Machine',
        description: 'Where the VPS runs, its size, and when it stops.',
        applies:
            'The time limits apply at once, also to a server that is running now. The location and the server type apply from the next start.',
    },
    {
        key: 'software',
        title: 'Software',
        description: 'What it runs and how it starts.',
        applies: FROM_NEXT_START,
    },
    {
        key: 'address',
        title: 'Address',
        description: 'A name for the server instead of an IP.',
        applies:
            "The name applies from the next start, and Wake on join whenever it's stopped.",
    },
    {
        key: 'properties',
        title: 'server.properties',
        description: 'Minecraft settings, written before every start.',
        applies: FROM_NEXT_START,
    },
    {
        key: 'players',
        title: 'Players',
        description: 'The whitelist and operators.',
        applies: FROM_NEXT_START,
    },
    {
        key: 'files',
        title: 'Start files',
        description: 'run.sh and user_jvm_args.txt.',
        applies: FROM_NEXT_START,
    },
    {
        key: 'manager',
        title: 'File manager',
        description:
            "The server's files. While it's stopped, changes wait here and go in on the next start. While it's online, they change at once.",
    },
    {
        key: 'world',
        title: 'World',
        description: `Saved worlds, uploads and imports. The current one is what the next start downloads. The newest ${props.world.keep} are kept, and so is every world that another one replaced.`,
    },
];

// Which section a server-form field is in, to jump to the first one with an error.
const fieldSections: Record<string, SectionKey> = {
    name: 'general',
    slug: 'general',
    description: 'general',
    visibility: 'general',
    icon_url: 'general',
    location: 'machine',
    fallback_locations: 'machine',
    server_type: 'machine',
    idle_minutes: 'machine',
    boot_timeout_minutes: 'machine',
    max_uptime_hours: 'machine',
    extra_ports: 'machine',
    software: 'software',
    minecraft_version: 'software',
    pack_url: 'software',
    pack_sha256: 'software',
    modrinth_project_id: 'software',
    modrinth_version_id: 'software',
    start_command: 'software',
    java_version: 'software',
    start_over: 'software',
    eula: 'software',
    subdomain: 'address',
    wake_on_join: 'address',
    extra_properties: 'properties',
    whitelist_players: 'players',
    ops_players: 'players',
    whitelist: 'players',
    ops: 'players',
    run_sh: 'files',
    user_jvm_args: 'files',
};

function sectionOf(field: string): SectionKey {
    if (field === 'props.white-list') {
        return 'players';
    }

    if (field.startsWith('props')) {
        return 'properties';
    }

    return fieldSections[field.split('.')[0]] ?? 'general';
}

const page = usePage();
const storageKey = `mvm:server-section:${props.server.slug}`;
const isSection = (value: unknown): value is SectionKey =>
    sections.some((item) => item.key === value);
const section = ref<SectionKey>('general');
const current = computed(
    () => sections.find((item) => item.key === section.value) ?? sections[0],
);
const isFormSection = computed(
    () => section.value !== 'world' && section.value !== 'manager',
);

// Kept once opened, so switching sections doesn't lose what's being typed in it.
const managerOpened = ref(false);
watch(section, (key) => (managerOpened.value ||= key === 'manager'));

// Sections with a field error from the last save.
const sectionsWithErrors = computed(() => {
    const errors = (page.props.errors ?? {}) as Record<string, string>;
    const keys = Object.keys(errors).filter(
        (key) =>
            ![
                'archive',
                'use',
                'delete_world',
                'import',
                'url',
                'direct',
                'version',
                'rollback',
            ].includes(key),
    );

    return new Set(keys.map(sectionOf));
});

// The file manager's open folder is in the address too (#6765): #manager/config/deep.
const managerFolder = ref('');

function address(): string {
    const folder =
        section.value === 'manager' && managerFolder.value !== ''
            ? `/${managerFolder.value.split('/').map(encodeURIComponent).join('/')}`
            : '';

    return `#${section.value}${folder}`;
}

function fromAddress(): { key: SectionKey; folder: string } | null {
    const [key, ...folder] = window.location.hash.slice(1).split('/');

    if (!isSection(key)) {
        return null;
    }

    try {
        return { key, folder: folder.map(decodeURIComponent).join('/') };
    } catch {
        // Not something this page wrote.
        return { key, folder: '' };
    }
}

function open(key: SectionKey): void {
    section.value = key;
    window.sessionStorage.setItem(storageKey, key);
    window.history.replaceState(window.history.state, '', address());
    rememberAddress();
}

/** A folder opened by the user is a step Back can undo. */
function showFolder(folder: string, step: boolean): void {
    managerFolder.value = folder;

    if (section.value === 'manager' && window.location.hash !== address()) {
        window.history[step ? 'pushState' : 'replaceState'](
            window.history.state,
            '',
            address(),
        );
        rememberAddress();
    }
}

// Back or Forward to another folder of this page. Inertia would build the page again from what
// it was then, and drop what's typed in the form: so it doesn't get to see these.
const path = computed(() => ServerController.edit.url(props.server.slug));

onUnmounted(
    onPopState(() => {
        const place =
            window.location.pathname === path.value ? fromAddress() : null;

        if (!place) {
            return false;
        }

        managerFolder.value = place.folder;
        section.value = place.key;
        window.sessionStorage.setItem(storageKey, place.key);
        rememberAddress();

        return true;
    }),
);

onMounted(() => {
    const place = fromAddress();
    const saved = window.sessionStorage.getItem(storageKey);
    const firstError = sections.find((item) =>
        sectionsWithErrors.value.has(item.key),
    );

    if (firstError) {
        open(firstError.key);
    } else if (place) {
        managerFolder.value = place.folder;
        open(place.key);
    } else if (isSection(saved)) {
        open(saved);
    }
});

// A failed save that keeps this page mounted: show the first section with an error.
watch(sectionsWithErrors, (withErrors) => {
    const firstError = sections.find((item) => withErrors.has(item.key));

    if (firstError && !withErrors.has(section.value)) {
        open(firstError.key);
    }
});

// Nothing typed is lost without a question (#6736): the settings, a file's text (FileManager asks
// for that itself) and an ordinary upload, which any other request from this page stops as well.
const { unsaved, markSaved } = useUnsavedForm(
    'server-form',
    `Your changes to ${props.server.name}'s settings aren't saved.`,
);
// Saving the settings normally goes to the list, which would close the file: then it stays here.
const fileUnsaved = ref(false);
const uploadingWorld = ref(false);
useLeaveGuard({
    lost: () =>
        uploadingWorld.value
            ? `${pickedName.value} is still uploading, and this stops it.`
            : null,
    onlyRequest: true,
});

// A refused save (#6732): the watch above opens the right section, this goes to the field.
// The browser's own checks are off (novalidate), because they can't show a message in a
// section that's hidden; ServerRequest checks the same rules.
async function showFirstError(errors: Record<string, string>): Promise<void> {
    await nextTick();
    focusFirstError(document.getElementById('server-form'), errors);
}

// "Machine and Players": where a refused save's problems are.
const problemSections = computed(() =>
    new Intl.ListFormat('en').format(
        sections
            .filter((item) => sectionsWithErrors.value.has(item.key))
            .map((item) => item.title),
    ),
);

const replacingLink = ref(false);

// While a link import runs, ask for its progress (and the archive list) every 3 s.
let linkPoll: number | undefined;

watch(
    () => props.linkImport?.state,
    (state) => {
        window.clearInterval(linkPoll);
        linkPoll = undefined;

        if (state === 'queued' || state === 'downloading') {
            linkPoll = window.setInterval(
                () => router.reload({ only: ['linkImport', 'world'] }),
                3000,
            );
        }
    },
    { immediate: true },
);
onUnmounted(() => window.clearInterval(linkPoll));

// Asks before another world takes the current one's place (#6731).
const replaceWorld = ref<InstanceType<typeof ReplaceWorld> | null>(null);
const currentWorld = computed(
    () => props.world.archives.find((archive) => archive.current) ?? null,
);

// S3 world storage (#6093): straight from the browser to the bucket.
const direct = useDirectUpload({
    start: WorldArchiveController.startDirect.url(props.server.slug),
    renew: WorldArchiveController.renewDirect.url(props.server.slug),
    complete: WorldArchiveController.completeDirect.url(props.server.slug),
    abort: WorldArchiveController.abortDirect.url(props.server.slug),
});
const directFile = ref<HTMLInputElement | null>(null);

// Upload opens the file picker, and choosing a file starts the upload (Shay: "I assumed
// clicking upload would just allow me to select a file and then upload it").
function startDirectUpload(): void {
    const input = directFile.value;
    const file = input?.files?.[0];

    if (!input || !file) {
        return;
    }

    // Emptied, so picking the same file again (after an error) still starts an upload.
    replaceWorld.value?.ask(
        () => {
            pickedName.value = file.name;
            void direct.upload(file).finally(() => (input.value = ''));
        },
        () => (input.value = ''),
    );
}

const pickedName = ref<string | null>(null);

// The ordinary upload form (#6092 follow-up): Cloudflare cuts a request over 100 MB off
// mid-upload, which Inertia sees as a network error and shows nothing for. So the size is
// checked before anything is sent, and a dropped upload says so.
const uploadError = ref<string | null>(null);
const uploadFile = ref<HTMLInputElement | null>(null);
const bigWorldHint =
    'Use "Import a big world" or "Import from a download link" below.';

function uploadPicked(): void {
    const file = uploadFile.value?.files?.[0];

    if (file) {
        pickedName.value = file.name;
        uploadFile.value?.form?.requestSubmit();
    }
}

function beforeUpload(): boolean {
    const file = uploadFile.value?.files?.[0];

    if (!file) {
        return false;
    }

    if (file.size > props.world.browserUploadMaxMb * 1024 * 1024) {
        uploadError.value = `That file is ${formatSize(file.size)}, and uploads from the browser stop at ${props.world.browserUploadMaxMb} MB. ${bigWorldHint}`;
        uploadFile.value!.value = '';

        return false;
    }

    uploadError.value = null;

    return (
        replaceWorld.value?.guard('upload-form', () => {
            uploadFile.value!.value = '';
        }) ?? true
    );
}

function uploadCancelled(): void {
    uploadError.value = 'Upload cancelled.';

    if (uploadFile.value) {
        uploadFile.value.value = '';
    }
}

function uploadDropped(): boolean {
    uploadError.value = `The upload didn't reach the app (the connection dropped or the file was too big). ${bigWorldHint}`;

    if (uploadFile.value) {
        uploadFile.value.value = '';
    }

    return false;
}

const lookingForImports = ref(false);

function lookForImports(): void {
    router.reload({
        only: ['imports'],
        onStart: () => (lookingForImports.value = true),
        onFinish: () => (lookingForImports.value = false),
    });
}

function formatDate(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString() : '';
}

function describe(archive: {
    source: string;
    uploaded_by: string | null;
}): string {
    if (archive.source === 'save') {
        return 'saved on stop';
    }

    const verb = archive.source === 'import' ? 'imported' : 'uploaded';

    return archive.uploaded_by ? `${verb} by ${archive.uploaded_by}` : verb;
}

defineOptions({
    layout: (page: { server: { name: string; slug: string } }) => ({
        breadcrumbs: [
            { title: 'Servers', href: index() },
            { title: page.server.name, href: edit(page.server.slug) },
        ],
    }),
});
</script>

<template>
    <Head :title="`Edit ${props.server.name}`" />

    <div class="px-4 py-6">
        <Heading
            class="mb-8"
            :title="`Edit ${props.server.name}`"
            description="Each section says when its changes apply."
        />

        <div class="flex flex-col gap-6 lg:flex-row lg:gap-12">
            <aside class="w-full lg:w-48 lg:shrink-0">
                <nav
                    class="flex flex-row flex-wrap gap-1 lg:flex-col"
                    aria-label="Server sections"
                    data-test="server-sections"
                >
                    <Button
                        v-for="item in sections"
                        :key="item.key"
                        type="button"
                        variant="ghost"
                        :class="[
                            'justify-start lg:w-full',
                            { 'bg-muted': section === item.key },
                        ]"
                        :aria-current="
                            section === item.key ? 'page' : undefined
                        "
                        :data-section="item.key"
                        @click="open(item.key)"
                    >
                        {{ item.title }}
                        <span
                            v-if="
                                item.key === 'manager' &&
                                props.world.fileChanges > 0 &&
                                !managerOpened
                            "
                            class="ml-auto rounded bg-muted px-1.5 text-xs"
                            >{{ props.world.fileChanges }}
                            <span class="sr-only">changes waiting</span></span
                        >
                        <span
                            v-if="sectionsWithErrors.has(item.key)"
                            class="ml-auto size-2 rounded-full bg-destructive"
                            aria-label="has an error"
                        />
                    </Button>
                    <!-- Another page, not a section of this one. -->
                    <div
                        class="border-l pl-1 lg:mt-2 lg:border-t lg:border-l-0 lg:pt-2 lg:pl-0"
                    >
                        <Button
                            variant="ghost"
                            class="justify-start lg:w-full"
                            as-child
                        >
                            <Link :href="serverLog(props.server.slug)"
                                >Log
                                <ArrowRight
                                    class="ml-auto size-4"
                                    aria-hidden="true"
                            /></Link>
                        </Button>
                    </div>
                </nav>
            </aside>

            <div class="min-w-0 flex-1 space-y-6 lg:max-w-xl">
                <Heading
                    variant="small"
                    :title="current.title"
                    :description="current.description"
                />
                <p
                    v-if="current.applies"
                    class="text-sm text-muted-foreground"
                    data-test="section-applies"
                >
                    {{ current.applies }}
                </p>

                <Form
                    v-show="isFormSection"
                    v-bind="ServerController.update.form(props.server.slug)"
                    id="server-form"
                    class="space-y-6"
                    novalidate
                    :options="{ preserveScroll: 'errors' }"
                    @error="showFirstError"
                    @success="markSaved"
                    :transform="
                        (data) => (fileUnsaved ? { ...data, stay: 1 } : data)
                    "
                    v-slot="{ errors, processing }"
                >
                    <ServerFields
                        :section="section"
                        :errors="errors"
                        :catalog="catalog"
                        :java-versions="javaVersions"
                        :software="software"
                        :dns-domain="dnsDomain"
                        :waker-address="wakerAddress"
                        :server="props.server"
                        :has-saved-world="world.archives.some((a) => a.current)"
                        :running="world.running"
                        :guest-starts="guestStarts"
                        :boot-timeouts="bootTimeouts"
                    />
                    <ServerConfigFields
                        :section="section"
                        :errors="errors"
                        :config="config"
                        :running="world.running"
                    />

                    <div class="flex flex-wrap items-center gap-4">
                        <Button :disabled="processing" data-test="save-server"
                            >Save</Button
                        >
                        <Button variant="ghost" as-child>
                            <Link :href="index()">Cancel</Link>
                        </Button>
                        <span
                            v-if="unsaved && Object.keys(errors).length === 0"
                            class="text-sm text-muted-foreground"
                            data-test="form-unsaved"
                            >Unsaved changes</span
                        >
                        <p
                            v-if="Object.keys(errors).length > 0"
                            class="text-sm text-destructive"
                            role="alert"
                            data-test="form-problems"
                        >
                            Not saved: {{ problemCount(errors) }} in
                            {{ problemSections }}
                        </p>
                    </div>
                </Form>

                <VersionUpdate
                    v-if="props.update"
                    v-show="section === 'software'"
                    :slug="props.server.slug"
                    :name="props.server.name"
                    :software="props.server.software"
                    :update="props.update"
                    :server-running="world.running"
                />

                <PackUpdate
                    v-else-if="props.packUpdate"
                    v-show="section === 'software'"
                    :slug="props.server.slug"
                    :name="props.server.name"
                    :pack="props.packUpdate"
                    :rollback="props.rollback"
                    :java-version="props.server.java_version"
                    :java-versions="props.javaVersions"
                    :server-running="world.running"
                />

                <section
                    v-else-if="props.rollback"
                    v-show="section === 'software'"
                    class="border-t pt-6"
                >
                    <RollBack
                        :slug="props.server.slug"
                        :name="props.server.name"
                        :rollback="props.rollback"
                        :server-running="world.running"
                    />
                </section>

                <section
                    v-if="
                        props.server.share_url ||
                        props.server.share_link_unreadable
                    "
                    v-show="section === 'general'"
                    class="space-y-3 border-t pt-6"
                    data-test="share-section"
                >
                    <Heading
                        variant="small"
                        title="Share link"
                        description="Anyone with this link can see and start this server, without an account. New link turns the old one off at once."
                    />
                    <p
                        v-if="props.server.share_url"
                        class="flex flex-wrap items-center gap-1 text-sm"
                    >
                        <code
                            class="rounded bg-muted px-1 py-0.5 font-mono break-all"
                            data-test="share-url"
                            >{{ props.server.share_url }}</code
                        >
                        <CopyAddress
                            :address="props.server.share_url"
                            :server-name="props.server.name"
                            :label="`Copy the share link of ${props.server.name}`"
                        />
                    </p>
                    <p
                        v-else
                        class="text-sm text-muted-foreground"
                        data-test="share-link-unreadable"
                    >
                        This link can't be shown any more, because APP_KEY
                        changed on the server. It still works for anyone who has
                        it. New link makes one you can copy.
                    </p>
                    <!-- Asked first (#6746): it can't be undone. -->
                    <Dialog v-model:open="replacingLink">
                        <DialogTrigger as-child>
                            <Button
                                variant="outline"
                                size="sm"
                                data-test="new-share-link"
                                >New link</Button
                            >
                        </DialogTrigger>
                        <DialogContent>
                            <Form
                                v-bind="
                                    ServerController.regenerateShareLink.form(
                                        props.server.slug,
                                    )
                                "
                                :options="{ preserveScroll: true }"
                                class="space-y-6"
                                @success="replacingLink = false"
                                v-slot="{ processing }"
                            >
                                <DialogHeader class="space-y-3">
                                    <DialogTitle
                                        >Replace the share link of
                                        {{ props.server.name }}?</DialogTitle
                                    >
                                    <DialogDescription>
                                        The current link stops working for
                                        everyone who has it.
                                    </DialogDescription>
                                </DialogHeader>
                                <DialogFooter class="gap-2">
                                    <DialogClose as-child>
                                        <Button variant="secondary"
                                            >Keep it</Button
                                        >
                                    </DialogClose>
                                    <Button
                                        type="submit"
                                        variant="destructive"
                                        :disabled="processing"
                                        data-test="confirm-new-share-link"
                                        >Replace link</Button
                                    >
                                </DialogFooter>
                            </Form>
                        </DialogContent>
                    </Dialog>
                </section>

                <FileManager
                    v-if="managerOpened"
                    v-show="section === 'manager'"
                    :slug="props.server.slug"
                    :max-upload-mb="props.world.browserUploadMaxMb"
                    :max-download-mb="props.world.fileDownloadMaxMb"
                    :folder="managerFolder"
                    @folder="showFolder"
                    @unsaved="(value) => (fileUnsaved = value)"
                />

                <section
                    v-show="section === 'world'"
                    class="space-y-4"
                    data-test="world-section"
                >
                    <p
                        v-if="props.world.storageProblem"
                        class="text-sm text-destructive"
                        data-test="world-storage-problem"
                    >
                        {{ props.world.storageProblem }}
                        <Link :href="worldStorage()" class="underline"
                            >Open World storage</Link
                        >
                    </p>

                    <ReplaceWorld ref="replaceWorld" :current="currentWorld" />
                    <p
                        v-if="props.world.archives.length === 0"
                        class="text-sm text-muted-foreground"
                        data-test="no-archives"
                    >
                        No saved world yet: the first start makes a new one.
                    </p>
                    <ul
                        v-else
                        class="divide-y rounded-xl border"
                        data-test="archives"
                    >
                        <li
                            v-for="archive in props.world.archives"
                            :key="archive.id"
                            class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm"
                            :data-test="`archive-${archive.id}`"
                        >
                            <div>
                                <p class="font-mono text-xs">
                                    {{ archive.file_name }}
                                    <span
                                        v-if="archive.current"
                                        class="ml-1 rounded bg-primary px-1.5 py-0.5 font-sans text-primary-foreground"
                                        >current</span
                                    >
                                    <span
                                        v-if="archive.pinned_for"
                                        class="ml-1 rounded bg-muted px-1.5 py-0.5 font-sans"
                                        >{{
                                            archive.start_over
                                                ? 'before starting over with'
                                                : 'before update to'
                                        }}
                                        {{ archive.pinned_for }}</span
                                    >
                                    <span
                                        v-if="archive.replaced"
                                        class="ml-1 rounded bg-muted px-1.5 py-0.5 font-sans"
                                        >kept: replaced by another world</span
                                    >
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ formatSize(archive.size) }} ·
                                    {{ describe(archive) }} ·
                                    {{ formatDate(archive.created_at) }}
                                </p>
                                <p
                                    v-if="!archive.checked"
                                    class="text-xs text-muted-foreground"
                                    data-test="archive-unchecked"
                                >
                                    Not checked yet: its next start checks the
                                    zip and works out its SHA-256.
                                </p>
                                <p
                                    v-if="archive.has_level === false"
                                    class="text-xs text-amber-700 dark:text-amber-400"
                                    data-test="archive-no-level"
                                >
                                    No level.dat in it, so there may be no
                                    world. That's fine for a server pack.
                                </p>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <UseWorld
                                    v-if="!archive.current"
                                    :slug="props.server.slug"
                                    :archive="archive"
                                    :file-changes="props.world.fileChanges"
                                    :disabled="props.world.running"
                                />
                                <Button variant="outline" size="sm" as-child>
                                    <a
                                        :href="
                                            WorldArchiveController.show.url([
                                                props.server.slug,
                                                archive.id,
                                            ])
                                        "
                                        :aria-label="`Download ${archive.file_name}`"
                                        download
                                        >Download</a
                                    >
                                </Button>
                                <DeleteWorld
                                    v-if="!archive.current"
                                    :slug="props.server.slug"
                                    :archive="archive"
                                    :disabled="props.world.running"
                                />
                            </div>
                        </li>
                    </ul>
                    <InputError
                        :message="$page.props.errors?.use"
                        data-test="use-world-error"
                    />
                    <InputError
                        :message="$page.props.errors?.delete_world"
                        data-test="delete-world-error"
                    />
                    <p
                        v-if="
                            props.world.running &&
                            props.world.archives.length > 1
                        "
                        class="text-sm text-muted-foreground"
                    >
                        Stop the server to use or delete another world.
                    </p>

                    <div
                        v-if="props.world.direct"
                        class="space-y-3"
                        data-test="direct-upload"
                    >
                        <Label for="direct-archive"
                            >Upload a world or modpack (.zip or .tar.gz)</Label
                        >
                        <input
                            id="direct-archive"
                            ref="directFile"
                            type="file"
                            accept=".zip,.gz,.tgz,application/zip,application/gzip,application/x-gzip"
                            class="sr-only"
                            :disabled="
                                props.world.running || direct.uploading.value
                            "
                            @change="startDirectUpload"
                        />
                        <p class="text-sm text-muted-foreground">
                            Up to {{ props.world.direct.maxGb }} GB, straight to
                            the S3 bucket (it needs the CORS rule from Admin →
                            World storage). It becomes the current world, and
                            the next start checks it.
                            <template v-if="props.world.running"
                                >Stop the server first.</template
                            >
                        </p>
                        <template v-if="direct.uploading.value">
                            <p class="text-sm" data-test="uploading-name">
                                Uploading {{ pickedName }}…
                            </p>
                            <progress
                                :value="direct.percent.value"
                                max="100"
                                class="w-full"
                            />
                            <p
                                class="text-sm text-muted-foreground"
                                data-test="direct-progress"
                            >
                                Keep this page open until it's done.
                                {{ direct.percent.value }}% ·
                                {{ formatSize(direct.sent.value) }} of
                                {{ formatSize(direct.total.value) }}
                                <template
                                    v-if="direct.bytesPerSecond.value > 0"
                                >
                                    ·
                                    {{
                                        formatSize(direct.bytesPerSecond.value)
                                    }}/s
                                </template>
                            </p>
                            <p
                                v-if="direct.waiting.value"
                                role="status"
                                class="text-sm text-amber-700 dark:text-amber-400"
                                data-test="direct-waiting"
                            >
                                {{ direct.waiting.value }}
                            </p>
                        </template>
                        <InputError
                            :message="direct.error.value ?? undefined"
                            data-test="direct-error"
                        />
                        <div class="flex gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                :disabled="
                                    direct.uploading.value ||
                                    props.world.running
                                "
                                data-test="upload-world"
                                @click="directFile?.click()"
                                >{{
                                    direct.uploading.value
                                        ? 'Uploading…'
                                        : 'Choose a file and upload'
                                }}</Button
                            >
                            <Button
                                v-if="direct.uploading.value"
                                type="button"
                                variant="ghost"
                                data-test="cancel-direct-upload"
                                @click="direct.cancel()"
                                >Cancel</Button
                            >
                        </div>
                    </div>

                    <Form
                        v-else
                        id="upload-form"
                        v-bind="
                            WorldArchiveController.store.form(props.server.slug)
                        "
                        class="space-y-3"
                        :options="{ preserveScroll: true }"
                        :on-before="beforeUpload"
                        :on-network-error="uploadDropped"
                        reset-on-success
                        @start="uploadingWorld = true"
                        @cancel="uploadCancelled"
                        @finish="uploadingWorld = false"
                        v-slot="{ errors, processing, progress, cancel }"
                    >
                        <Label for="archive"
                            >Upload a world or modpack (.zip or .tar.gz)</Label
                        >
                        <input
                            id="archive"
                            ref="uploadFile"
                            type="file"
                            name="archive"
                            accept=".zip,.gz,.tgz,application/zip,application/gzip,application/x-gzip"
                            class="sr-only"
                            :disabled="props.world.running"
                            @change="uploadPicked"
                        />
                        <p class="text-sm text-muted-foreground">
                            Up to {{ props.world.browserUploadMaxMb }} MB. It
                            becomes the current world: the server folder is
                            unpacked from it on the next start. Bigger worlds:
                            import them below.
                            <template v-if="props.world.running"
                                >Stop the server first.</template
                            >
                        </p>
                        <p
                            v-if="processing"
                            class="text-sm"
                            data-test="uploading-name"
                        >
                            Uploading {{ pickedName }}…
                        </p>
                        <template v-if="processing">
                            <progress
                                :value="progress?.percentage ?? 0"
                                max="100"
                                class="w-full"
                            />
                            <p
                                class="text-sm text-muted-foreground"
                                data-test="upload-progress"
                            >
                                Keep this page open until it's done.
                                {{ progress?.percentage ?? 0 }}%
                            </p>
                        </template>
                        <InputError
                            :message="uploadError ?? errors.archive"
                            data-test="upload-error"
                        />
                        <div class="flex gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                :disabled="processing || props.world.running"
                                data-test="upload-world"
                                @click="uploadFile?.click()"
                                >{{
                                    processing
                                        ? 'Uploading…'
                                        : 'Choose a file and upload'
                                }}</Button
                            >
                            <Button
                                v-if="processing"
                                type="button"
                                variant="ghost"
                                data-test="cancel-upload"
                                @click="cancel"
                                >Cancel</Button
                            >
                        </div>
                    </Form>

                    <div
                        class="space-y-3 border-t pt-4"
                        data-test="world-import"
                    >
                        <p class="text-sm font-medium">Import a big world</p>
                        <p class="text-sm text-muted-foreground">
                            Copy the .zip or .tar.gz to the server's import
                            folder on your world storage yourself (sftp, rsync
                            or any S3 client), then pick it here. Nothing is
                            copied again: the next start downloads it from there
                            and checks it.
                        </p>
                        <p
                            v-if="props.imports?.folder"
                            class="text-sm"
                            data-test="import-folder"
                        >
                            Folder:
                            <span class="font-mono text-xs break-all">{{
                                props.imports.folder
                            }}</span>
                        </p>
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="lookingForImports"
                            data-test="look-for-imports"
                            @click="lookForImports"
                            >Look for files</Button
                        >
                        <p
                            v-if="props.imports?.error"
                            class="text-sm text-destructive"
                            data-test="import-error"
                        >
                            {{ props.imports.error }}
                        </p>
                        <p
                            v-else-if="
                                props.imports &&
                                props.imports.files.length === 0
                            "
                            class="text-sm text-muted-foreground"
                            data-test="no-imports"
                        >
                            No zips waiting in the import folder.
                        </p>
                        <ul
                            v-else-if="props.imports"
                            class="divide-y rounded-xl border"
                            data-test="imports"
                        >
                            <li
                                v-for="file in props.imports.files"
                                :key="file.name"
                                class="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm"
                            >
                                <div>
                                    <p class="font-mono text-xs break-all">
                                        {{ file.name }}
                                    </p>
                                    <p class="text-xs text-muted-foreground">
                                        {{ formatSize(file.size) }} ·
                                        {{ formatDate(file.modified_at) }}
                                    </p>
                                    <p
                                        v-if="!file.usable"
                                        class="text-xs text-destructive"
                                    >
                                        {{
                                            file.size === 0
                                                ? 'It is empty.'
                                                : 'Rename it to letters, digits, dots, dashes and underscores first.'
                                        }}
                                    </p>
                                </div>
                                <Form
                                    v-if="file.usable"
                                    :id="`import-form-${file.name}`"
                                    :on-before="
                                        () =>
                                            replaceWorld?.guard(
                                                `import-form-${file.name}`,
                                            ) ?? true
                                    "
                                    v-bind="
                                        WorldArchiveController.import.form(
                                            props.server.slug,
                                        )
                                    "
                                    :options="{ preserveScroll: true }"
                                    v-slot="{ processing }"
                                >
                                    <input
                                        type="hidden"
                                        name="name"
                                        :value="file.name"
                                    />
                                    <Button
                                        type="submit"
                                        variant="outline"
                                        size="sm"
                                        :disabled="
                                            processing || props.world.running
                                        "
                                        :aria-label="`Use ${file.name}`"
                                        >Use this</Button
                                    >
                                </Form>
                            </li>
                        </ul>
                        <InputError :message="$page.props.errors?.import" />
                    </div>

                    <div class="space-y-3 border-t pt-4" data-test="world-link">
                        <Label for="world-link-url"
                            >Import from a download link</Label
                        >
                        <p class="text-sm text-muted-foreground">
                            An https:// link straight to the .zip or .tar.gz (a
                            pre-signed S3 link, your old host's backup link, a
                            direct Dropbox or Drive link), up to
                            {{ props.linkMaxGb }} GB. The app downloads it into
                            world storage itself, and the next start checks it.
                            The link isn't kept.
                        </p>
                        <Form
                            id="link-form"
                            :on-before="
                                () => replaceWorld?.guard('link-form') ?? true
                            "
                            v-bind="
                                WorldArchiveController.importLink.form(
                                    props.server.slug,
                                )
                            "
                            class="space-y-3"
                            :options="{ preserveScroll: true }"
                            reset-on-success
                            v-slot="{ errors, processing }"
                        >
                            <input
                                id="world-link-url"
                                name="url"
                                type="url"
                                inputmode="url"
                                autocomplete="off"
                                placeholder="https://"
                                class="flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs"
                                :disabled="props.world.running"
                            />
                            <InputError :message="errors.url" />
                            <Button
                                type="submit"
                                variant="outline"
                                :disabled="
                                    processing ||
                                    props.world.running ||
                                    props.linkImport?.state === 'queued' ||
                                    props.linkImport?.state === 'downloading'
                                "
                                data-test="import-link"
                                >Import</Button
                            >
                        </Form>
                        <div
                            v-if="props.linkImport"
                            class="text-sm"
                            data-test="link-import-status"
                            :data-state="props.linkImport.state"
                        >
                            <p v-if="props.linkImport.state === 'queued'">
                                Waiting for the queue to download from
                                {{ props.linkImport.host }}…
                            </p>
                            <template
                                v-else-if="
                                    props.linkImport.state === 'downloading'
                                "
                            >
                                <progress
                                    v-if="props.linkImport.total"
                                    :value="props.linkImport.bytes"
                                    :max="props.linkImport.total"
                                    class="w-full"
                                />
                                <p class="text-muted-foreground">
                                    Downloading from
                                    {{ props.linkImport.host }}:
                                    {{ formatSize(props.linkImport.bytes) }}
                                    <template v-if="props.linkImport.total"
                                        >of
                                        {{
                                            formatSize(props.linkImport.total)
                                        }}</template
                                    >
                                </p>
                            </template>
                            <p
                                v-else-if="props.linkImport.state === 'done'"
                                class="text-muted-foreground"
                            >
                                Imported {{ props.linkImport.file_name }} ({{
                                    formatSize(props.linkImport.bytes)
                                }}) from {{ props.linkImport.host }}.
                            </p>
                            <p v-else class="text-destructive">
                                The import from
                                {{ props.linkImport.host }} failed:
                                {{ props.linkImport.error }}
                            </p>
                        </div>
                    </div>
                </section>
            </div>
        </div>
        <LeaveDialog />
    </div>
</template>
