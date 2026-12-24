<script setup lang="ts">
import { ref, watch } from 'vue';
import type { ServerStatus, ServerSummary } from '@/types/servers';

/**
 * Tells a screen reader when a server comes online, stops or fails (#6758): one status line
 * per list, only when the state changes, never for a countdown.
 */
const props = defineProps<{
    servers: ServerSummary[];
}>();

const news: Partial<Record<ServerStatus, string>> = {
    online: 'is online',
    stopped: 'has stopped',
    failed: "didn't start",
    stop_failed: "couldn't be stopped",
};

const message = ref('');

// Compared by value: a status poll replaces the whole list each time.
watch(
    () => new Map(props.servers.map(({ id, status }) => [id, status])),
    (now, before) => {
        const changes = props.servers
            .filter(
                ({ id }) => before.has(id) && before.get(id) !== now.get(id),
            )
            .filter(({ status }) => news[status])
            .map(({ name, status }) => `${name} ${news[status]}.`);

        if (changes.length > 0) {
            message.value = changes.join(' ');
        }
    },
);
</script>

<template>
    <p role="status" class="sr-only" data-test="server-news">{{ message }}</p>
</template>
