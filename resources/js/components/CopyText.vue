<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { useCopy } from '@/composables/useCopy';

// A button that copies a longer text (the file editor's, the log's), asked for on the click.
const props = defineProps<{ label: string; text: () => string }>();

const { state, copy } = useCopy();
</script>

<template>
    <Button
        type="button"
        variant="outline"
        size="sm"
        data-test="copy-text"
        @click="copy(props.text())"
        ><span aria-live="polite">{{
            state === 'copied'
                ? 'Copied'
                : state === 'failed'
                  ? "Couldn't copy: select it instead"
                  : label
        }}</span></Button
    >
</template>
