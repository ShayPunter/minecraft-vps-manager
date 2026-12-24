<script setup lang="ts">
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { formatMoment } from '@/lib/utils';

// Asked before an upload or an import takes the current world's place (#6731).
const props = defineProps<{
    // When the current world was saved; null when there is none, and then nothing is asked.
    current: { created_at: string | null } | null;
}>();

const waiting = ref<{ go: () => void; cancel?: () => void } | null>(null);
const open = computed({
    get: () => waiting.value !== null,
    set: (value) => {
        if (!value) {
            const asked = waiting.value;
            waiting.value = null;
            asked?.cancel?.();
        }
    },
});
let agreed = false;

/** Runs `go` at once, or after a yes. */
function ask(go: () => void, cancel?: () => void): void {
    if (props.current === null) {
        go();
    } else {
        waiting.value = { go, cancel };
    }
}

/**
 * For a form's on-before: false until the question is answered with yes, which sends the form
 * again.
 */
function guard(formId: string, cancel?: () => void): boolean {
    if (props.current === null || agreed) {
        agreed = false;

        return true;
    }

    ask(() => {
        agreed = true;
        (document.getElementById(formId) as HTMLFormElement).requestSubmit();
    }, cancel);

    return false;
}

function confirm(): void {
    const asked = waiting.value;
    waiting.value = null;
    asked?.go();
}

defineExpose({ ask, guard });
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent data-test="replace-world">
            <DialogHeader class="space-y-3">
                <DialogTitle
                    >Replace the world saved on
                    {{ formatMoment(props.current?.created_at) }}?</DialogTitle
                >
                <DialogDescription>
                    It's kept, and you can switch back under World with "Use
                    this world".
                </DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2">
                <Button variant="secondary" @click="open = false"
                    >Cancel</Button
                >
                <Button data-test="confirm-replace" @click="confirm"
                    >Replace it</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
