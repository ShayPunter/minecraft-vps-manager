<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * Says quietly that the statuses on the page are old, because the last few checks failed
 * (#6733). `since` comes from useStatusPoll and is null again after the next answer.
 */
const props = defineProps<{
    since: number | null;
}>();

const now = ref(Date.now());
let timer: ReturnType<typeof setInterval> | undefined;

onMounted(() => {
    timer = setInterval(() => (now.value = Date.now()), 5_000);
});
onBeforeUnmount(() => clearInterval(timer));

const ago = computed(() => {
    const minutes = Math.floor(
        Math.max(0, now.value - (props.since ?? now.value)) / 60_000,
    );

    return minutes < 1 ? 'less than a minute ago' : `${minutes} min ago`;
});
</script>

<template>
    <p
        v-if="since !== null"
        role="status"
        class="text-sm text-amber-800 dark:text-amber-400"
        data-test="stale-note"
    >
        Can't update right now. Last checked {{ ago }}.
    </p>
</template>
