<script setup lang="ts">
import { Loader2Icon } from '@lucide/vue';
import { Badge } from '@/components/ui/badge';
import type { ServerLook, ServerSummary } from '@/types/servers';

/** A server's status on every page (#6740): four looks, always with the words. */
defineProps<{
    server: ServerSummary;
}>();

// Each at least 4.5:1 for its text, in both themes.
const looks: Record<ServerLook, string> = {
    online: 'border-transparent bg-green-700 text-white',
    moving: 'border-transparent bg-amber-100 text-amber-900 dark:bg-amber-900 dark:text-amber-100',
    attention: 'border-transparent bg-red-700 text-white',
    off: 'text-foreground',
};
</script>

<template>
    <Badge
        variant="outline"
        class="max-w-full shrink whitespace-normal"
        :class="looks[server.look]"
        :data-look="server.look"
        data-test="server-status"
    >
        <Loader2Icon
            v-if="server.look === 'moving'"
            class="animate-spin motion-reduce:animate-none"
            aria-hidden="true"
        />{{ server.status_label }}</Badge
    >
</template>
