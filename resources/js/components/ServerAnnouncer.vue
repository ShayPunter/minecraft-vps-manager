<script setup lang="ts">
import { ref, watch } from 'vue';
import type { ServerSummary } from '@/types/servers';

/**
 * Tells a screen reader when a server comes online, stops or fails (#6758): one status line
 * per list, only when the state changes, never for a countdown.
 */
const props = defineProps<{
    servers: ServerSummary[];
}>();

function news(server: ServerSummary): string | null {
    switch (server.status) {
        case 'online':
            return `${server.name} is online.`;
        case 'stopped':
        case 'failed':
            return server.start_failed || server.status === 'failed'
                ? `${server.name} didn't start.`
                : `${server.name} has stopped.`;
        case 'stop_failed':
            return `${server.name} couldn't be stopped.`;
        default:
            return null;
    }
}

const message = ref('');

// Compared by value: a status poll replaces the whole list each time.
watch(
    () => new Map(props.servers.map(({ id, status }) => [id, status])),
    (now, before) => {
        const changes = props.servers
            .filter(
                ({ id }) => before.has(id) && before.get(id) !== now.get(id),
            )
            .map(news)
            .filter((line) => line !== null);

        if (changes.length > 0) {
            message.value = changes.join(' ');
        }
    },
);
</script>

<template>
    <p role="status" class="sr-only" data-test="server-news">{{ message }}</p>
</template>
