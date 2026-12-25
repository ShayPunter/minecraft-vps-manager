<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import ServerLogController from '@/actions/App/Http/Controllers/Admin/ServerLogController';
import CopyText from '@/components/CopyText.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { shortDateTime } from '@/lib/dates';
import { edit, index, log as show } from '@/routes/admin/servers';

type LogLine = {
    id: number;
    source: 'setup' | 'prepare' | 'minecraft' | 'fallback' | 'watchdog';
    line: string;
    at: string | null;
};

type RunOption = {
    id: number;
    status: string;
    status_label: string;
    started_at: string | null;
    ended_at: string | null;
};

const props = defineProps<{
    server: { name: string; slug: string };
    runs: RunOption[];
    run: {
        id: number;
        status_label: string;
        active: boolean;
        error: string | null;
        started_at: string | null;
    } | null;
    lines: LogLine[];
    // There are more than these: the page opens with the newest.
    older: boolean;
    sourceLabels: Record<LogLine['source'], string>;
    retentionDays: number;
    maxLines: number;
}>();

defineOptions({
    layout: (page: { server: { name: string; slug: string } }) => ({
        breadcrumbs: [
            { title: 'Servers', href: index() },
            { title: page.server.name, href: edit(page.server.slug) },
            { title: 'Log', href: show(page.server.slug) },
        ],
    }),
});

// Kept here, not in props: polling appends to it without a page visit.
const lines = ref<LogLine[]>([...props.lines]);
const statusLabel = ref(props.run?.status_label ?? '');
const error = ref(props.run?.error ?? null);
const active = ref(props.run?.active ?? false);
const follow = ref(true);
// Not all of the run is here: it opens with the newest lines, and an open tab keeps only the
// newest maxLines (#5753).
const trimmed = ref(props.older);
const box = ref<HTMLElement | null>(null);
let timer: ReturnType<typeof setInterval> | null = null;

// The VPS sends new lines every 2 s; the page asks every 2 s (Shay, Nov 29: a live log).
const POLL_MS = 2000;
const IDLE_POLL_MS = 5000;
// A dead connection can leave a request hanging: that's a failed one too (#6757).
const POLL_TIMEOUT_MS = 10_000;

// A quiet server and a dead connection must not look the same: after this many failed requests in
// a row the page says so.
const FAILURES_SHOWN = 3;
const failures = ref(0);
// What the last failed request got: an HTTP status, or null for no answer at all.
const failedWith = ref<number | null>(null);
const notUpdating = computed(() => {
    if (
        failures.value > 0 &&
        (failedWith.value === 401 || failedWith.value === 419)
    ) {
        return 'Not updating: you were signed out. Reload the page and sign in again.';
    }

    if (failures.value < FAILURES_SHOWN) {
        return null;
    }

    return failedWith.value === null
        ? 'Not updating: no connection. Trying again.'
        : `Not updating: the app answered ${failedWith.value}. Trying again.`;
});
let asking = false;

function failed(httpStatus: number | null): void {
    failures.value++;
    failedWith.value = httpStatus;
}

// Lines worth seeing first: Java's errors and stack traces, then warnings.
const ERROR_PATTERN =
    /\b(ERROR|FATAL|SEVERE)\b|Exception|^\s*at [\w$.]+\(|Caused by:|crash|Main process exited/i;
const WARN_PATTERN = /\bWARN(ING)?\b/;

const filter = ref('');
const errorsOnly = ref(false);

function level(line: LogLine): 'error' | 'warn' | null {
    if (ERROR_PATTERN.test(line.line)) {
        return 'error';
    }

    return WARN_PATTERN.test(line.line) ? 'warn' : null;
}

const shown = computed(() => {
    const needle = filter.value.trim().toLowerCase();

    return lines.value.filter(
        (line) =>
            (!errorsOnly.value || level(line) !== null) &&
            (needle === '' || line.line.toLowerCase().includes(needle)),
    );
});

const filtering = computed(
    () => errorsOnly.value || filter.value.trim() !== '',
);
const count = computed(() => {
    const all = lines.value.length.toLocaleString();

    return filtering.value
        ? `${shown.value.length.toLocaleString()} of ${all} lines`
        : `${all} lines`;
});

/** What's on screen, as it reads there. */
const shownText = (): string =>
    shown.value
        .map((line) => `[${props.sourceLabels[line.source]}] ${line.line}`)
        .join('\n');

// Scrolling up to read stops following; scrolling back to the bottom follows again.
function onScroll(): void {
    if (!box.value) {
        return;
    }

    const { scrollTop, scrollHeight, clientHeight } = box.value;
    follow.value = scrollHeight - scrollTop - clientHeight < 40;
}

async function scrollDown(): Promise<void> {
    await nextTick();

    if (follow.value && box.value) {
        box.value.scrollTop = box.value.scrollHeight;
    }
}

// Showing the newest run (not an older one picked from the list): follow the next start too.
const onNewest = props.run === null || props.run.id === props.runs[0]?.id;

async function poll(): Promise<void> {
    // One at a time: two with the same `after` would bring the same lines twice.
    if (asking) {
        return;
    }

    asking = true;
    const after =
        lines.value.length > 0 ? lines.value[lines.value.length - 1].id : 0;
    const url = ServerLogController.lines.url(props.server.slug, {
        query: props.run ? { run: props.run.id, after } : {},
    });

    try {
        const response = await fetch(url, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: AbortSignal.timeout(POLL_TIMEOUT_MS),
        });

        if (!response.ok) {
            failed(response.status);

            return;
        }

        const data = (await response.json()) as {
            lines: LogLine[];
            active: boolean;
            status_label: string;
            error: string | null;
            latest_run: number | null;
        };
        failures.value = 0;

        if (
            onNewest &&
            data.latest_run !== null &&
            data.latest_run !== (props.run?.id ?? null)
        ) {
            stopPolling();
            router.get(
                ServerLogController.show.url(props.server.slug),
                {},
                { replace: true },
            );

            return;
        }

        lines.value.push(...data.lines);

        const excess = lines.value.length - props.maxLines;

        if (excess > 0) {
            lines.value.splice(0, excess);
            trimmed.value = true;
        }
        statusLabel.value = data.status_label;
        error.value = data.error;

        if (active.value !== data.active) {
            active.value = data.active;
            startPolling();
        }

        if (data.lines.length > 0) {
            await scrollDown();
        }
    } catch {
        // Offline for a moment: the next tick tries again.
        failed(null);
    } finally {
        asking = false;
    }
}

// Every 2 s while a run goes on; slower while waiting for the next start.
function startPolling(): void {
    stopPolling();

    if (active.value || onNewest) {
        timer = setInterval(
            () => void poll(),
            active.value ? POLL_MS : IDLE_POLL_MS,
        );
    }
}

function stopPolling(): void {
    if (timer) {
        clearInterval(timer);
        timer = null;
    }
}

function pickRun(event: Event): void {
    const id = (event.target as HTMLSelectElement).value;
    router.get(
        ServerLogController.show.url(props.server.slug, { query: { run: id } }),
    );
}

onMounted(() => {
    void scrollDown();

    startPolling();
});

onBeforeUnmount(stopPolling);
</script>

<template>
    <Head :title="`Log: ${server.name}`" />

    <div class="flex flex-col gap-4 p-4">
        <Heading
            :title="`Log: ${server.name}`"
            :description="`What the VPS and Minecraft printed. Kept after the VPS is deleted, for ${retentionDays} days.`"
        />

        <p
            role="status"
            class="text-sm font-medium empty:hidden"
            data-test="log-not-updating"
        >
            {{ notUpdating }}
        </p>

        <p
            v-if="!run"
            class="text-sm text-muted-foreground"
            data-test="no-runs"
        >
            This server hasn't been started yet. Its log shows up here as soon
            as it is.
        </p>

        <template v-else>
            <div class="flex flex-wrap items-center gap-4 text-sm">
                <label class="flex items-center gap-2">
                    <span class="font-medium">Run</span>
                    <select
                        class="h-9 rounded-md border border-input bg-transparent px-3 text-sm dark:bg-input/30"
                        data-test="run-picker"
                        @change="pickRun"
                    >
                        <option
                            v-for="option in runs"
                            :key="option.id"
                            :value="option.id"
                            :selected="option.id === run.id"
                        >
                            {{ shortDateTime(option.started_at) }} ·
                            {{ option.status_label }}
                        </option>
                    </select>
                </label>
                <span data-test="run-status"
                    >{{ statusLabel
                    }}<template v-if="active && !notUpdating">
                        · updating live</template
                    ></span
                >
                <label class="flex items-center gap-2">
                    <input
                        v-model="follow"
                        type="checkbox"
                        class="size-4"
                        data-test="log-follow"
                        @change="scrollDown"
                    />
                    Follow new lines
                </label>
                <label class="flex items-center gap-2">
                    <input
                        v-model="errorsOnly"
                        type="checkbox"
                        class="size-4"
                        data-test="log-errors-only"
                    />
                    Errors and warnings only
                </label>
                <input
                    v-model="filter"
                    type="search"
                    placeholder="Filter lines"
                    aria-label="Filter lines"
                    class="h-9 rounded-md border border-input bg-transparent px-3 text-sm dark:bg-input/30"
                    data-test="log-filter"
                />
                <span
                    class="text-muted-foreground tabular-nums"
                    data-test="log-count"
                    >{{ count }}</span
                >
                <div class="flex gap-2">
                    <CopyText label="Copy" :text="shownText" />
                    <Button variant="outline" size="sm" as-child>
                        <a
                            :href="
                                ServerLogController.download.url(server.slug, {
                                    query: { run: run.id },
                                })
                            "
                            data-test="log-download"
                            >Download log</a
                        >
                    </Button>
                </div>
            </div>

            <p
                v-if="error"
                class="rounded-md border border-destructive/40 p-3 text-sm text-destructive"
                data-test="run-error"
            >
                {{ error }}
            </p>

            <div
                ref="box"
                class="h-[70vh] overflow-auto rounded-xl border border-sidebar-border/70 bg-black p-3 font-mono text-xs leading-5 text-neutral-100 focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-none"
                tabindex="0"
                role="region"
                aria-label="Log lines"
                data-test="log-lines"
                @scroll="onScroll"
            >
                <p
                    v-if="trimmed"
                    class="text-neutral-400"
                    data-test="log-trimmed"
                >
                    Showing the newest {{ lines.length.toLocaleString() }}
                    lines.
                </p>
                <p v-if="lines.length === 0" class="text-neutral-400">
                    No log lines yet.
                    <template v-if="active"
                        >The first ones come once the VPS is made.</template
                    >
                </p>
                <p
                    v-if="lines.length > 0 && shown.length === 0"
                    class="text-neutral-400"
                    data-test="log-no-match"
                >
                    No lines match.
                </p>
                <div
                    v-for="line in shown"
                    :key="line.id"
                    class="break-all whitespace-pre-wrap"
                    :class="{
                        'text-red-400': level(line) === 'error',
                        'text-amber-300': level(line) === 'warn',
                        'text-sky-300': line.source === 'watchdog',
                    }"
                    :data-level="level(line) ?? undefined"
                >
                    <span class="text-neutral-400 select-none"
                        >[{{ sourceLabels[line.source] }}]
                    </span>
                    {{ line.line }}
                </div>
            </div>

            <p class="text-sm text-muted-foreground" data-test="log-clock">
                Runs are listed in your own time. The times in the lines are the
                server's clock, which is UTC.
            </p>
            <p class="text-sm text-muted-foreground">
                <Link :href="index()" class="underline">Back to servers</Link>
            </p>
        </template>
    </div>
</template>
