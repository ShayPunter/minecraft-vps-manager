<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, useId } from 'vue';

/** A server's description, cut after three lines with a way to read the rest (#6764). */
defineProps<{
    text: string;
}>();

const id = useId();
const box = ref<HTMLElement | null>(null);
const open = ref(false);
const cut = ref(false);
let sizes: ResizeObserver | undefined;

// Only the browser knows where the lines end, and it changes with the width.
const measure = (): void => {
    if (box.value !== null && !open.value) {
        cut.value = box.value.scrollHeight > box.value.clientHeight + 1;
    }
};

onMounted(() => {
    measure();
    sizes = new ResizeObserver(measure);
    sizes.observe(box.value!);
});
onBeforeUnmount(() => sizes?.disconnect());
</script>

<template>
    <div class="text-sm text-muted-foreground">
        <p
            :id="id"
            ref="box"
            class="[overflow-wrap:anywhere]"
            :class="{ 'line-clamp-3': !open }"
            data-test="server-description"
        >
            {{ text }}
        </p>
        <button
            v-if="cut || open"
            type="button"
            class="cursor-pointer underline underline-offset-4"
            :aria-expanded="open"
            :aria-controls="id"
            @click="open = !open"
        >
            {{ open ? 'Show less' : 'Show more' }}
        </button>
    </div>
</template>
