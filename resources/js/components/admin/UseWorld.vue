<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { ref } from 'vue';
import WorldArchiveController from '@/actions/App/Http/Controllers/Admin/WorldArchiveController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { formatMoment } from '@/lib/utils';

// "Use this world" (#6731): a kept archive becomes the current world again.
defineProps<{
    slug: string;
    archive: {
        id: number;
        file_name: string;
        created_at: string | null;
        software: string | null;
    };
    // File manager changes waiting for the next start: made for the current world.
    fileChanges: number;
    disabled: boolean;
}>();

const open = ref(false);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button
                type="button"
                variant="outline"
                size="sm"
                :disabled="disabled"
                :aria-label="`Use this world: ${archive.file_name}`"
                >Use this world</Button
            >
        </DialogTrigger>
        <DialogContent>
            <Form
                v-bind="
                    WorldArchiveController.useWorld.form([slug, archive.id])
                "
                :options="{ preserveScroll: true }"
                class="space-y-6"
                @finish="open = false"
                v-slot="{ processing }"
            >
                <DialogHeader class="space-y-3">
                    <DialogTitle
                        >Use the world saved on
                        {{ formatMoment(archive.created_at) }}?</DialogTitle
                    >
                    <DialogDescription>
                        The next start uses it<template v-if="archive.software"
                            >, on {{ archive.software }}</template
                        >. The current world is kept, so you can switch back.
                        <template v-if="fileChanges > 0"
                            >Changes waiting in the file manager are
                            dropped.</template
                        >
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button variant="secondary">Cancel</Button>
                    </DialogClose>
                    <Button
                        type="submit"
                        :disabled="processing"
                        data-test="confirm-use-world"
                        >Use this world</Button
                    >
                </DialogFooter>
            </Form>
        </DialogContent>
    </Dialog>
</template>
