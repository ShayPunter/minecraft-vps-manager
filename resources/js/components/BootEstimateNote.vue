<script setup lang="ts">
import { computed } from 'vue';
import { useElapsed } from '@/composables/useCountdown';
import type { ServerSummary } from '@/types/servers';

/**
 * How long a start usually takes, and while it's going how long is left (#5379), or that it
 * takes longer than usual (#6743). The usual time is the middle of the last few starts, so
 * about half of them go past it.
 */
const props = defineProps<{
    server: ServerSummary;
}>();

/** Without a usual time, when "a few minutes" stops being true. */
const A_WHILE = 600;

const elapsed = useElapsed(() => props.server.boot_elapsed_seconds);

// Rounded the same way before and after Start, so the time doesn't jump when it's pressed.
const minutes = (seconds: number): number =>
    Math.max(1, Math.round(seconds / 60));

const text = computed(() => {
    const typical = props.server.typical_boot_seconds;
    const soFar = elapsed.value;

    if (typical !== null) {
        if (soFar === null) {
            return `Usually ready in about ${minutes(typical)} min.`;
        }

        return soFar < typical
            ? `About ${minutes(typical - soFar)} min left.`
            : `Taking longer than usual (${minutes(soFar)} min so far).`;
    }

    if (props.server.installs_pack) {
        return `The first start of a modpack can take up to an hour${soFar === null ? '' : ` (${minutes(soFar)} min so far)`}.`;
    }

    return soFar !== null && soFar >= A_WHILE
        ? `This can take a while (${minutes(soFar)} min so far).`
        : 'This takes a few minutes.';
});
</script>

<template>
    {{ text }}
</template>
