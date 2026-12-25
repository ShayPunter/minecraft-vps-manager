<script setup lang="ts">
import { Download, File as FileIcon, Folder, Trash2 } from '@lucide/vue';
import { computed, onMounted, ref, watch } from 'vue';
import ServerFileController from '@/actions/App/Http/Controllers/Admin/ServerFileController';
import CopyText from '@/components/CopyText.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useLeaveGuard } from '@/composables/useLeaveGuard';

// A server's files. Stopped (#6116): nothing here changes the saved world, every edit is a
// pending change that the next start puts on it. Online (#6496): the folder on its VPS, changed
// at once; the stop saves it with the world. Every answer says which one it is (`run`), and a
// change says which one it was made on, so it's never put on the other. All calls are fetch() and answer 200 with
// `error` when something can't be done.

const props = defineProps<{
    slug: string;
    maxUploadMb: number;
    maxDownloadMb: number;
    // The folder in the page's address (#6765): the first one, and where Back goes.
    folder: string;
}>();
// The open folder, and whether the user went there (or it's where they were already).
const emit = defineEmits<{
    folder: [path: string, step: boolean];
    // Text in the editor that isn't saved.
    unsaved: [unsaved: boolean];
}>();

type Entry = {
    name: string;
    path: string;
    folder: boolean;
    size: number | null;
    change: 'new' | 'changed' | null;
    usable: boolean;
    link?: boolean;
};
type Pending = {
    list: {
        id: number;
        action: 'write' | 'upload' | 'delete' | 'folder';
        path: string;
        size: number | null;
        by: string | null;
        at: string | null;
    }[];
    applied: boolean;
    other_world: boolean;
};
// The file isn't the one that was opened any more (#6753). `version` is '' when it's gone.
type Conflict = {
    path: string;
    version: string;
    by: string | null;
    at: string | null;
};
type Answer = {
    error?: string;
    conflict?: Conflict;
    pending?: Pending;
    folder?: string;
    entries?: Entry[];
    path?: string;
    contents?: string;
    version?: string;
    note?: string | null;
    run?: number | null;
    busy?: boolean;
    restarting?: boolean;
    discarded?: number;
    file?: Blob;
};

const folder = ref('');
const entries = ref<Entry[] | null>(null);
const pending = ref<Pending | null>(null);
const error = ref<string | null>(null);
// A file that couldn't be opened: it can still be downloaded.
const unopened = ref<string | null>(null);
// The app answered the last call with a reason, so it wasn't the connection.
let refused = false;
const status = ref<string | null>(null);
const busy = ref(false);

// The run whose folder is on screen, null = the saved world.
const shownRun = ref<number | null>(null);
// The run the last answer named, and whether the server is between the two (starting, stopping).
const serverRun = ref<number | null>(null);
const serverBusy = ref(false);
const live = computed(
    () => (editor.value ? serverRun.value : shownRun.value) !== null,
);
const restarting = ref(false);
const runField = (run: number | null) => (run === null ? '' : String(run));
// Something changed on the running server since Minecraft last started.
const needsRestart = ref(false);

const editor = ref<{
    path: string;
    text: string;
    original: string;
    // A textarea turns CRLF into LF: put them back on save.
    crlf: boolean;
    note: string | null;
    run: number | null;
    // What the file was when it was opened: a save only replaces that (#6753).
    version: string;
} | null>(null);
const conflict = ref<Conflict | null>(null);
// The server started or stopped while the file was open, so it can't be saved where it was.
const moved = computed(
    () =>
        editor.value !== null &&
        !serverBusy.value &&
        serverRun.value !== editor.value.run,
);
const changed = computed(
    () => editor.value !== null && editor.value.text !== editor.value.original,
);
watch(changed, (value) => emit('unsaved', value));
useLeaveGuard({
    lost: () =>
        changed.value && editor.value
            ? `Your text in ${editor.value.path} isn't saved.`
            : null,
});

// Finding a file in a long folder.
const LONG_FOLDER = 20;
const filter = ref('');
watch(folder, () => (filter.value = ''));
const listed = computed(() => {
    const needle = filter.value.trim().toLowerCase();

    return (entries.value ?? []).filter(({ name }) =>
        name.toLowerCase().includes(needle),
    );
});

// Back or Forward: the address names another folder than the one shown. Typed text stays until
// the editor is closed.
watch(
    () => props.folder,
    (path) => {
        if (path !== folder.value && !changed.value) {
            status.value = null;
            void closeEditor();
        }
    },
);

const crumbs = computed(() => {
    const parts = folder.value === '' ? [] : folder.value.split('/');

    return parts.map((name, i) => ({
        name,
        path: parts.slice(0, i + 1).join('/'),
    }));
});

const verbs = {
    write: 'Edit',
    upload: 'Upload',
    delete: 'Delete',
    folder: 'New folder',
};

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** Null when it was refused or failed; `error` then says why. */
async function call(
    route: { url: string; method: string },
    body?: FormData | Record<string, string | number[]>,
): Promise<Answer | null> {
    busy.value = true;
    error.value = null;
    unopened.value = null;
    refused = false;

    try {
        const isForm = body instanceof FormData;
        const response = await fetch(route.url, {
            method: route.method.toUpperCase(),
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
                ...(body && !isForm
                    ? { 'Content-Type': 'application/json' }
                    : {}),
            },
            body: isForm ? body : body ? JSON.stringify(body) : undefined,
        });

        if (!response.ok) {
            error.value =
                response.status === 401 || response.status === 419
                    ? 'You were signed out. Reload the page and sign in again.'
                    : `The app answered ${response.status}. Try again.`;

            return null;
        }

        if (response.headers.has('Content-Disposition')) {
            return { file: await response.blob() };
        }

        const answer = (await response.json()) as Answer;
        pending.value = answer.pending ?? pending.value;

        // "Too many tries" (TooManyTries) says nothing about the server.
        if (answer.run !== undefined) {
            restarting.value = answer.restarting ?? false;
            serverBusy.value = answer.busy ?? false;

            if (serverRun.value !== answer.run) {
                serverRun.value = answer.run;
                needsRestart.value = false;
            }
        }

        conflict.value = answer.conflict ?? null;

        if (answer.error !== undefined) {
            error.value = answer.error;
            refused = true;

            return null;
        }

        return answer;
    } catch {
        error.value =
            "The app couldn't be reached (the connection dropped, or an upload was too big).";

        return null;
    } finally {
        busy.value = false;
    }
}

async function open(path: string, step = false): Promise<void> {
    const answer = await call(
        ServerFileController.index(props.slug, { query: { folder: path } }),
    );

    if (answer?.entries) {
        folder.value = answer.folder ?? '';
        entries.value = answer.entries;
        shownRun.value = answer.run ?? null;
        emit('folder', folder.value, step);
    }
}

/** A change to the shown folder. When the server started or stopped since, show what's there now. */
async function change(
    route: { url: string; method: string },
    body: FormData | Record<string, string>,
): Promise<Answer | null> {
    const answer = await call(route, body);

    if (!answer && serverRun.value !== shownRun.value) {
        await refresh();
    }

    return answer;
}

/** After a change: show the folder again, keeping an error the change left. */
async function refresh(): Promise<void> {
    const kept = error.value;
    await open(folder.value);

    // The open folder can be gone, e.g. when the change that made it was discarded.
    if (error.value !== null && folder.value !== '') {
        await open('');
    }

    error.value = kept ?? error.value;
}

async function edit(path: string): Promise<void> {
    status.value = null;
    const answer = await call(
        ServerFileController.show(props.slug, { query: { path } }),
    );

    if (answer?.contents !== undefined) {
        const text = answer.contents.replaceAll('\r\n', '\n');
        editor.value = {
            path,
            text,
            original: text,
            crlf: text !== answer.contents,
            note: answer.note ?? null,
            run: answer.run ?? null,
            version: answer.version ?? '',
        };
    } else if (refused) {
        unopened.value = path;
    }
}

const downloading = ref<string | null>(null);

/** Fetched, not linked to: a refusal is shown here instead of taking the page away. */
async function download(path: string): Promise<void> {
    status.value = null;
    downloading.value = path;
    const answer = await call(
        ServerFileController.download(props.slug, { query: { path } }),
    );
    downloading.value = null;

    if (answer?.file) {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(answer.file);
        link.download = path.slice(path.lastIndexOf('/') + 1);
        link.click();
        // After the browser has taken it.
        window.setTimeout(() => URL.revokeObjectURL(link.href), 60_000);
    }
}

/** Cmd+S or Ctrl+S in the editor. */
function saveKey(event: KeyboardEvent): void {
    if (
        (event.metaKey || event.ctrlKey) &&
        !event.altKey &&
        !event.shiftKey &&
        event.key.toLowerCase() === 's'
    ) {
        event.preventDefault();

        if (canSave.value) {
            void save();
        }
    }
}

const canSave = computed(
    () =>
        !busy.value && changed.value && !moved.value && conflict.value === null,
);

async function save(): Promise<void> {
    const file = editor.value;

    if (!file) {
        return;
    }

    const saved = await call(ServerFileController.update(props.slug), {
        path: file.path,
        contents: file.crlf ? file.text.replaceAll('\n', '\r\n') : file.text,
        run: runField(file.run),
        version: file.version,
    });

    // These say it themselves, next to what can be done about it.
    if (conflict.value || moved.value || serverBusy.value) {
        error.value = null;
    }

    if (saved) {
        editor.value = null;
        changedOnServer(file.run);
        status.value =
            file.run === null
                ? `Saved ${file.path}. It goes in on the next start.`
                : `Saved ${file.path} on the server.`;
        await refresh();
    }
}

/** The other folder has to hold the version that was opened, or the save is a conflict there. */
async function saveWhereItIsNow(): Promise<void> {
    if (editor.value) {
        editor.value.run = serverRun.value;
        await save();
    }
}

/** Replaces the version the conflict named; one that came after it is a conflict again. */
async function overwrite(): Promise<void> {
    if (editor.value && conflict.value) {
        editor.value.version = conflict.value.version;
        await save();
    }
}

async function closeEditor(): Promise<void> {
    editor.value = null;
    conflict.value = null;
    error.value = null;

    if (props.folder !== folder.value) {
        await open(props.folder);
    } else if (serverRun.value !== shownRun.value) {
        await refresh();
    }
}

/** The time today, else the date with it. */
function when(iso: string): string {
    const date = new Date(iso);
    const time = date.toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
    });

    return date.toDateString() === new Date().toDateString()
        ? time
        : `${date.toLocaleDateString([], { day: 'numeric', month: 'short' })}, ${time}`;
}

const conflictText = computed(() => {
    const c = conflict.value;

    if (!c) {
        return '';
    }

    const gone = c.version === '';
    const at = c.at ? ` at ${when(c.at)}` : '';

    if (c.by) {
        return `${c.by} ${gone ? 'deleted' : 'changed'} this file${at}, after you opened it.`;
    }

    return gone
        ? "This file isn't there any more."
        : `This file has changed since you opened it.${serverRun.value === null ? '' : ' Minecraft or a plugin may have written it.'}`;
});

const picker = ref<HTMLInputElement | null>(null);
const uploading = ref<string | null>(null);
useLeaveGuard({
    lost: () =>
        uploading.value ? `${uploading.value} is still uploading.` : null,
    onlyUnload: true,
});

// On a running server an upload replaces the file at once, so it asks first (#6754). Stopped, it
// waits as a change that can be discarded.
const replacing = ref<{ files: File[]; names: string[] } | null>(null);

async function upload(): Promise<void> {
    const files = [...(picker.value?.files ?? [])];

    if (picker.value) {
        picker.value.value = '';
    }

    status.value = null;
    const names = live.value
        ? files
              .map((file) => file.name)
              .filter((name) =>
                  entries.value?.some(
                      (entry) => entry.name === name && !entry.folder,
                  ),
              )
        : [];

    if (names.length > 0) {
        replacing.value = { files, names };
    } else {
        await send(files, []);
    }
}

async function replace(): Promise<void> {
    const asked = replacing.value;
    replacing.value = null;

    if (asked) {
        await send(asked.files, asked.names);
    }
}

async function send(files: File[], replaceable: string[]): Promise<void> {
    let done = 0;

    for (const file of files) {
        if (file.size > props.maxUploadMb * 1024 * 1024) {
            error.value = `${file.name} is over the ${props.maxUploadMb} MB limit.`;
            break;
        }

        const form = new FormData();
        form.append('folder', folder.value);
        form.append('file', file);
        form.append('run', runField(shownRun.value));

        if (replaceable.includes(file.name)) {
            form.append('replace', '1');
        }

        uploading.value = file.name;

        if (!(await change(ServerFileController.upload(props.slug), form))) {
            // It came to the server after this page listed the folder.
            if (conflict.value) {
                error.value = null;
                replacing.value = {
                    files: files.slice(done),
                    names: [...replaceable, file.name],
                };
            }

            break;
        }

        done++;
    }

    uploading.value = null;

    if (done > 0) {
        changedOnServer(shownRun.value);
        status.value = `Uploaded ${done === 1 ? files[0].name : `${done} files`}${live.value ? ' to the server' : ''}.${live.value ? '' : ' Goes in on the next start.'}`;
        await refresh();
    }
}

const newFolder = ref('');

async function makeFolder(): Promise<void> {
    const name = newFolder.value.trim();
    status.value = null;

    if (name === '') {
        return;
    }

    const path = folder.value === '' ? name : `${folder.value}/${name}`;

    if (
        await change(ServerFileController.makeFolder(props.slug), {
            path,
            run: runField(shownRun.value),
        })
    ) {
        newFolder.value = '';
        await refresh();
    }
}

// On a running server a delete can't be taken back, so it asks first.
const deleting = ref<Entry | null>(null);

function askToRemove(entry: Entry): void {
    if (live.value) {
        deleting.value = entry;
    } else {
        void remove(entry.path);
    }
}

async function remove(path: string): Promise<void> {
    status.value = null;
    deleting.value = null;
    const run = shownRun.value;

    if (
        await change(ServerFileController.destroy(props.slug), {
            path,
            run: runField(run),
        })
    ) {
        changedOnServer(run);
        await refresh();
    }
}

function changedOnServer(run: number | null): void {
    needsRestart.value ||= run !== null;
}

const askRestart = ref(false);

async function restart(): Promise<void> {
    askRestart.value = false;
    status.value = null;

    if (await call(ServerFileController.restart(props.slug))) {
        needsRestart.value = false;
        status.value =
            'Minecraft is restarting. Players can join again once it has loaded.';
    }
}

// Typed text and uploads are gone after a discard, so it asks (#6754). A waiting delete or new
// folder is made again in a click.
const discarding = ref<Pending['list'] | null>(null);
const discardTitle = computed(() => {
    const changes = discarding.value ?? [];

    if (changes.length !== 1) {
        return `Discard all ${changes.length} changes?`;
    }

    return changes[0].action === 'upload'
        ? `Discard the upload of ${changes[0].path}?`
        : `Discard the change to ${changes[0].path}?`;
});

function askToDiscard(changes: Pending['list']): void {
    if (
        changes.length > 1 ||
        changes.some(({ action }) => action === 'write' || action === 'upload')
    ) {
        discarding.value = changes;
    } else {
        void discard(changes);
    }
}

/** Only what was on screen: a change someone else made meanwhile stays. */
async function discard(changes: Pending['list']): Promise<void> {
    status.value = null;
    discarding.value = null;
    const answer = await call(
        ServerFileController.discard({ server: props.slug }),
        { ids: changes.map(({ id }) => id) },
    );

    if (answer) {
        const [first] = changes;
        status.value =
            changes.length === 1
                ? `Discarded: ${verbs[first.action]} ${first.path}.`
                : `Discarded ${answer.discarded ?? changes.length} changes.`;
    }

    await refresh();
}

function formatSize(bytes: number): string {
    if (bytes >= 1024 ** 3) {
        return `${(bytes / 1024 ** 3).toFixed(1)} GB`;
    }

    if (bytes >= 1024 ** 2) {
        return `${(bytes / 1024 ** 2).toFixed(1)} MB`;
    }

    return bytes >= 1024 ? `${Math.round(bytes / 1024)} KB` : `${bytes} B`;
}

onMounted(async () => {
    await open(props.folder);

    // An address from before the folder was deleted: the top one, and still why.
    if (error.value !== null && props.folder !== '') {
        await refresh();
    }
});
</script>

<template>
    <section class="space-y-4" data-test="file-manager">
        <p
            v-if="error"
            class="text-sm text-destructive"
            role="alert"
            data-test="files-error"
        >
            {{ error }}
            <button
                v-if="unopened"
                type="button"
                class="underline underline-offset-4"
                data-test="download-unopened"
                @click="download(unopened)"
            >
                Download it instead
            </button>
        </p>
        <p v-if="status" class="text-sm" role="status" data-test="files-status">
            {{ status }}
        </p>

        <div
            v-if="live"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border px-3 py-2"
            data-test="live-files"
        >
            <p class="min-w-0 flex-1 basis-64 text-sm">
                <template v-if="restarting">Minecraft is restarting.</template>
                <template v-else-if="needsRestart"
                    >Restart Minecraft so it reads your changes.</template
                >
                <template v-else
                    >These are the running server's files. A change is there at
                    once, but most only count after Minecraft
                    restarts.</template
                >
            </p>
            <Button
                type="button"
                :variant="needsRestart ? 'default' : 'outline'"
                size="sm"
                :disabled="busy || restarting"
                data-test="restart-minecraft"
                @click="askRestart = true"
                >Restart Minecraft</Button
            >
        </div>

        <form
            v-if="editor"
            class="space-y-3"
            data-test="file-editor"
            @submit.prevent="save"
            @keydown="saveKey"
        >
            <Label for="file-contents" class="font-mono break-all">{{
                editor.path
            }}</Label>
            <p
                v-if="editor.note"
                class="text-sm text-muted-foreground"
                data-test="file-note"
            >
                {{ editor.note }}
            </p>
            <textarea
                id="file-contents"
                v-model="editor.text"
                rows="22"
                spellcheck="false"
                autocomplete="off"
                autocapitalize="off"
                class="w-full rounded-md border border-input bg-transparent px-3 py-2 font-mono text-sm shadow-xs focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none dark:bg-input/30"
            />
            <div
                v-if="moved"
                class="space-y-3 rounded-xl border px-3 py-2"
                role="alert"
                data-test="file-moved"
            >
                <p class="text-sm">
                    <template v-if="serverRun === null"
                        >The server has stopped. Save this to the saved world
                        instead? It goes in on the next start.</template
                    >
                    <template v-else
                        >The server has started. Save this on the running server
                        instead?</template
                    >
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button
                        type="button"
                        size="sm"
                        :disabled="busy"
                        @click="saveWhereItIsNow"
                        >{{
                            serverRun === null
                                ? 'Save to the saved world'
                                : 'Save on the running server'
                        }}</Button
                    >
                    <CopyText
                        label="Copy my text"
                        :text="() => editor?.text ?? ''"
                    />
                </div>
            </div>
            <div
                v-else-if="conflict"
                class="space-y-3 rounded-xl border px-3 py-2"
                role="alert"
                data-test="file-conflict"
            >
                <p class="text-sm">
                    {{ conflictText }} Your text isn't saved yet.
                </p>
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-if="conflict.version !== ''"
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="busy"
                        @click="edit(editor.path)"
                        >Load theirs</Button
                    >
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="busy"
                        @click="overwrite"
                        >{{
                            conflict.version === ''
                                ? 'Save anyway'
                                : 'Overwrite'
                        }}</Button
                    >
                    <CopyText
                        label="Copy my text"
                        :text="() => editor?.text ?? ''"
                    />
                </div>
            </div>
            <div
                v-else-if="serverBusy"
                class="flex flex-wrap items-center gap-3 rounded-xl border px-3 py-2"
                role="alert"
                data-test="file-busy"
            >
                <p class="min-w-0 flex-1 basis-64 text-sm">
                    The server is starting, stopping or updating. Your text
                    stays here: save it again in a moment.
                </p>
                <CopyText
                    label="Copy my text"
                    :text="() => editor?.text ?? ''"
                />
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    type="submit"
                    :disabled="!canSave"
                    aria-keyshortcuts="Control+S Meta+S"
                    >Save file</Button
                >
                <Button
                    type="button"
                    variant="ghost"
                    :disabled="busy"
                    @click="closeEditor"
                    >{{ changed ? 'Close without saving' : 'Close' }}</Button
                >
                <span
                    v-if="changed"
                    class="text-sm text-muted-foreground"
                    data-test="file-unsaved"
                    >Unsaved changes</span
                >
            </div>
        </form>

        <template v-else-if="entries">
            <nav
                class="flex flex-wrap items-center gap-1 text-sm"
                aria-label="Folder"
                data-test="file-crumbs"
            >
                <button
                    type="button"
                    class="rounded underline-offset-4 hover:underline"
                    :aria-current="folder === '' ? 'page' : undefined"
                    @click="open('', true)"
                >
                    Server folder
                </button>
                <template v-for="crumb in crumbs" :key="crumb.path">
                    <span aria-hidden="true" class="text-muted-foreground"
                        >/</span
                    >
                    <button
                        type="button"
                        class="rounded break-all underline-offset-4 hover:underline"
                        :aria-current="
                            folder === crumb.path ? 'page' : undefined
                        "
                        @click="open(crumb.path, true)"
                    >
                        {{ crumb.name }}
                    </button>
                </template>
            </nav>

            <div
                v-if="entries.length > LONG_FOLDER"
                class="flex flex-wrap items-center gap-3"
            >
                <Input
                    v-model="filter"
                    type="search"
                    placeholder="Filter this folder"
                    aria-label="Filter this folder"
                    autocomplete="off"
                    class="w-56"
                    data-test="files-filter"
                />
                <span
                    class="text-sm text-muted-foreground tabular-nums"
                    role="status"
                    data-test="files-count"
                    >{{
                        filter.trim() === ''
                            ? `${entries.length} files and folders`
                            : `${listed.length} of ${entries.length}`
                    }}</span
                >
            </div>

            <p v-if="listed.length === 0" class="text-sm text-muted-foreground">
                {{
                    entries.length === 0
                        ? 'This folder is empty.'
                        : 'Nothing here has that in its name.'
                }}
            </p>
            <ul
                v-else
                class="divide-y rounded-xl border"
                :aria-busy="busy"
                data-test="files"
            >
                <li
                    v-for="entry in listed"
                    :key="entry.path"
                    class="flex items-center gap-2 px-3 py-1.5 text-sm"
                    :data-path="entry.path"
                >
                    <Folder
                        v-if="entry.folder"
                        class="size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <FileIcon
                        v-else
                        class="size-4 shrink-0 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <button
                        type="button"
                        class="min-w-0 rounded text-left font-mono text-xs break-all underline-offset-4 hover:underline disabled:no-underline disabled:opacity-60"
                        :disabled="busy || !entry.usable"
                        :title="
                            entry.usable
                                ? undefined
                                : entry.link
                                  ? 'This is a link. The file manager doesn\'t follow links.'
                                  : 'This name has characters the file manager can\'t handle.'
                        "
                        @click="
                            entry.folder
                                ? open(entry.path, true)
                                : edit(entry.path)
                        "
                    >
                        {{ entry.name }}
                    </button>
                    <span
                        v-if="entry.change"
                        class="shrink-0 rounded bg-muted px-1.5 py-0.5 text-xs"
                        >{{ entry.change }}</span
                    >
                    <span
                        class="ml-auto shrink-0 text-xs text-muted-foreground tabular-nums"
                        >{{
                            entry.size === null ? '' : formatSize(entry.size)
                        }}</span
                    >
                    <Button
                        v-if="!entry.folder"
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-7 shrink-0"
                        :disabled="busy || !entry.usable"
                        :aria-label="`Download ${entry.name}`"
                        :title="
                            downloading === entry.path
                                ? 'Downloading…'
                                : 'Download'
                        "
                        @click="download(entry.path)"
                    >
                        <Download
                            class="size-4"
                            :class="{
                                'animate-pulse': downloading === entry.path,
                            }"
                        />
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-7 shrink-0"
                        :disabled="busy || !entry.usable"
                        :aria-label="`Delete ${entry.name}`"
                        @click="askToRemove(entry)"
                    >
                        <Trash2 class="size-4" />
                    </Button>
                </li>
            </ul>

            <div class="flex flex-wrap items-end gap-4">
                <div>
                    <input
                        ref="picker"
                        type="file"
                        multiple
                        class="sr-only"
                        tabindex="-1"
                        aria-label="Files to upload into this folder"
                        @change="upload"
                    />
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="busy"
                        data-test="upload-files"
                        @click="picker?.click()"
                        >{{
                            uploading
                                ? `Uploading ${uploading}…`
                                : 'Upload here'
                        }}</Button
                    >
                </div>
                <form class="flex items-end gap-2" @submit.prevent="makeFolder">
                    <div class="grid gap-1">
                        <Label for="new-folder">New folder</Label>
                        <Input
                            id="new-folder"
                            v-model="newFolder"
                            autocomplete="off"
                            class="w-44"
                        />
                    </div>
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="busy || newFolder.trim() === ''"
                        >Make folder</Button
                    >
                </form>
            </div>
            <p class="text-sm text-muted-foreground">
                Text files up to 256 KB open here. Any file up to
                {{ props.maxDownloadMb }} MB can be downloaded. Uploads go up to
                {{ props.maxUploadMb }} MB each and replace a file with the same
                name.
            </p>
        </template>
        <p v-else-if="busy" class="text-sm text-muted-foreground">
            Reading the files…
        </p>

        <div
            v-if="pending && pending.list.length > 0"
            class="space-y-3 border-t pt-4"
            data-test="pending-changes"
        >
            <h3 class="text-sm font-medium">
                {{
                    pending.applied
                        ? 'In this run'
                        : `Waiting for the next start (${pending.list.length})`
                }}
            </h3>
            <p class="text-sm text-muted-foreground">
                <template v-if="pending.applied"
                    >This run started with these changes. They leave this list
                    once the stop has saved the world.</template
                >
                <template v-else
                    >The saved world stays as it is until then. If a start
                    fails, the changes stay here.</template
                >
            </p>
            <p
                v-if="pending.other_world && !pending.applied"
                class="text-sm"
                data-test="other-world"
            >
                The current world was replaced after some of these were made.
                The next start puts them on the new one: discard the ones that
                don't belong there.
            </p>
            <ul class="divide-y rounded-xl border">
                <li
                    v-for="change in pending.list"
                    :key="change.id"
                    class="flex items-center gap-2 px-3 py-1.5 text-sm"
                >
                    <span class="shrink-0 text-muted-foreground">{{
                        verbs[change.action]
                    }}</span>
                    <span class="min-w-0"
                        ><span class="font-mono text-xs break-all">{{
                            change.path
                        }}</span>
                        <span
                            v-if="change.by || change.at"
                            class="block text-xs text-muted-foreground"
                            data-test="change-author"
                            >{{
                                [
                                    change.by && `by ${change.by}`,
                                    change.at && when(change.at),
                                ]
                                    .filter(Boolean)
                                    .join(', ')
                            }}</span
                        ></span
                    >
                    <Button
                        v-if="!pending.applied"
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="ml-auto shrink-0"
                        :disabled="busy"
                        :aria-label="`Discard: ${verbs[change.action]} ${change.path}`"
                        @click="askToDiscard([change])"
                        >Discard</Button
                    >
                </li>
            </ul>
            <Button
                v-if="!pending.applied"
                type="button"
                variant="outline"
                size="sm"
                :disabled="busy"
                @click="askToDiscard(pending.list)"
                >Discard all</Button
            >
        </div>

        <Dialog
            :open="deleting !== null"
            @update:open="(open) => !open && (deleting = null)"
        >
            <DialogContent data-test="delete-dialog">
                <DialogHeader>
                    <DialogTitle class="break-all"
                        >Delete {{ deleting?.name }}?</DialogTitle
                    >
                    <DialogDescription
                        >It's deleted from the running server at once{{
                            deleting?.folder ? ', with everything in it' : ''
                        }}. The last saved world still has it if it was there
                        when the server last stopped.</DialogDescription
                    >
                </DialogHeader>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="deleting = null"
                        >Cancel</Button
                    >
                    <Button
                        type="button"
                        variant="destructive"
                        @click="deleting && remove(deleting.path)"
                        >Delete</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="discarding !== null"
            @update:open="(open) => !open && (discarding = null)"
        >
            <DialogContent data-test="discard-dialog">
                <DialogHeader>
                    <DialogTitle class="break-all">{{
                        discardTitle
                    }}</DialogTitle>
                    <DialogDescription
                        >{{
                            discarding?.length === 1
                                ? discarding[0].action === 'upload'
                                    ? 'The uploaded file is deleted.'
                                    : 'Your edit is deleted.'
                                : 'Your edits and uploads are deleted.'
                        }}
                        The saved world stays as it is.</DialogDescription
                    >
                </DialogHeader>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="discarding = null"
                        >{{
                            discarding?.length === 1 ? 'Keep it' : 'Keep them'
                        }}</Button
                    >
                    <Button
                        type="button"
                        variant="destructive"
                        @click="discarding && discard(discarding)"
                        >{{
                            discarding?.length === 1
                                ? 'Discard change'
                                : 'Discard changes'
                        }}</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog
            :open="replacing !== null"
            @update:open="(open) => !open && (replacing = null)"
        >
            <DialogContent data-test="replace-dialog">
                <DialogHeader>
                    <DialogTitle class="break-all"
                        >Replace
                        {{
                            replacing?.names.length === 1
                                ? replacing.names[0]
                                : `${replacing?.names.length} files`
                        }}
                        on the running server?</DialogTitle
                    >
                    <DialogDescription class="break-words"
                        ><template v-if="(replacing?.names.length ?? 0) > 1"
                            >{{ replacing?.names.join(', ') }}. </template
                        >The upload takes its place at once. The last saved
                        world still has the old one if it was there when the
                        server last stopped.</DialogDescription
                    >
                </DialogHeader>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="replacing = null"
                        >Cancel</Button
                    >
                    <Button type="button" variant="destructive" @click="replace"
                        >Replace</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="askRestart">
            <DialogContent data-test="restart-dialog">
                <DialogHeader>
                    <DialogTitle>Restart Minecraft?</DialogTitle>
                    <DialogDescription
                        >It saves the world and starts again on the same VPS.
                        Everyone who's playing is disconnected until it has
                        loaded.</DialogDescription
                    >
                </DialogHeader>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="askRestart = false"
                        >Cancel</Button
                    >
                    <Button type="button" @click="restart">Restart</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </section>
</template>
