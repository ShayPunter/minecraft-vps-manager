<script setup lang="ts">
import { Check, Copy } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { useCopy } from '@/composables/useCopy';

// A Copy button for an online server's address (#5450): copies exactly what's shown.
const props = defineProps<{
    address: string;
    serverName: string;
    /** Defaults to "Copy the address of <name>". */
    label?: string;
}>();

const { state, copy } = useCopy();
</script>

<template>
    <Button
        type="button"
        variant="ghost"
        size="sm"
        class="h-auto min-h-7 max-w-full gap-1 px-2 py-1 align-middle whitespace-normal max-md:min-h-11"
        :aria-label="label ?? `Copy the address of ${serverName}`"
        data-test="copy-address"
        @click="copy(props.address)"
    >
        <Check v-if="state === 'copied'" class="size-3.5" />
        <Copy v-else class="size-3.5" />
        <span aria-live="polite">{{
            state === 'copied'
                ? 'Copied'
                : state === 'failed'
                  ? "Couldn't copy: select it instead"
                  : 'Copy'
        }}</span>
    </Button>
</template>
