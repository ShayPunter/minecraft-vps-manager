<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    announce,
    canTellWhenReady,
    isWatched,
    stopWatching,
    watchUntilReady,
} from '@/composables/useReadyNotice';
import type { ServerSummary } from '@/types/servers';

/** "Tell me when it's ready", while a server starts (#6766). */
const props = defineProps<{
    server: ServerSummary;
}>();

const asking = ref(false);
const starting = computed(() =>
    ['provisioning', 'booting', 'starting'].includes(props.server.status),
);
const waiting = computed(() => isWatched(props.server.slug));

async function press(): Promise<void> {
    asking.value = true;

    try {
        await watchUntilReady(props.server.slug);
    } finally {
        asking.value = false;
    }
}

watch(
    () => props.server.status,
    (status) => {
        if (!waiting.value || starting.value) {
            return;
        }

        const { name, slug, start_failed: failed } = props.server;

        if (status === 'online') {
            announce(slug, `${name} is ready`, 'Copy the address and join.');
        } else if (status === 'stopped' && failed) {
            announce(
                slug,
                `${name} didn't start`,
                'The page says what you can do.',
            );
        } else {
            stopWatching(slug); // Someone stopped it.
        }
    },
);

onUnmounted(() => stopWatching(props.server.slug));
</script>

<template>
    <div
        v-if="starting && canTellWhenReady"
        class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted-foreground"
        data-test="ready-notice"
    >
        <p v-if="waiting" role="status">
            You'll get a message and a sound when it's ready. Keep this page
            open until then.
        </p>
        <template v-else>
            <Button
                variant="outline"
                size="sm"
                class="h-auto min-h-8 py-1 whitespace-normal"
                :disabled="asking"
                @click="press"
                >Tell me when it's ready</Button
            >
            <span>This page has to stay open for it.</span>
        </template>
    </div>
</template>
