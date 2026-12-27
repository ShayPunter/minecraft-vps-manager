<script setup lang="ts">
import { Form, router } from '@inertiajs/vue3';
import { onUnmounted, watch } from 'vue';
import VersionUpdateController from '@/actions/App/Http/Controllers/Admin/VersionUpdateController';
import { Button } from '@/components/ui/button';
import type { UpdateProgress } from '@/types/servers';

// How a server's updates go (#6115, modpacks #7095): the one that runs, the last one, and the
// one that waits, with its Cancel. The slot is the form for a new one.

const props = defineProps<{
    slug: string;
    progress: UpdateProgress;
}>();

const states: Record<string, string> = {
    waiting: 'creating the VPS',
    installing: 'putting the new version on the saved world and starting it',
    started: 'the new version runs; the next stop saves it',
};

// While an update runs, follow it.
let poll: number | undefined;

watch(
    () => props.progress.running !== null,
    (running) => {
        window.clearInterval(poll);
        poll = undefined;

        if (running) {
            poll = window.setInterval(
                () =>
                    router.reload({
                        only: [
                            'server',
                            'update',
                            'packUpdate',
                            'rollback',
                            'world',
                        ],
                    }),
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
</script>

<template>
    <p
        v-if="progress.running"
        class="text-sm"
        role="status"
        data-test="update-running"
    >
        Updating to {{ progress.running.to }}:
        {{ states[progress.running.state] ?? progress.running.state }}.
        <template v-if="progress.running.maintenance"
            >Nobody can join, and it stops by itself.</template
        >
    </p>
    <template v-else>
        <p
            v-if="progress.last"
            class="text-sm"
            :class="
                progress.last.state === 'failed'
                    ? 'text-destructive'
                    : 'text-muted-foreground'
            "
            data-test="update-last"
        >
            <template v-if="progress.last.state === 'failed'"
                >The update to {{ progress.last.to }} ({{
                    formatDate(progress.last.at)
                }}) didn't work, so the version and world from before are still
                in use. {{ progress.last.error }}</template
            >
            <template v-else
                >Last updated to {{ progress.last.to }} on
                {{ formatDate(progress.last.at) }}.</template
            >
        </p>

        <Form
            v-if="progress.queued"
            v-bind="VersionUpdateController.destroy.form(slug)"
            :options="{ preserveScroll: true }"
            class="flex flex-wrap items-center gap-3"
            v-slot="{ processing }"
        >
            <p class="text-sm" data-test="update-queued">
                The next start updates it to {{ progress.queued }}.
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
        <slot v-else />
    </template>
</template>
