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
import { formatMoment, formatSize } from '@/lib/utils';

// Delete a world that isn't the current one, for good (#6842).
defineProps<{
    slug: string;
    archive: {
        id: number;
        file_name: string;
        size: number;
        created_at: string | null;
        // Set when it's the way back from an update or a start over.
        pinned_for: string | null;
        start_over: boolean;
    };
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
                :aria-label="`Delete this world: ${archive.file_name}`"
                >Delete</Button
            >
        </DialogTrigger>
        <DialogContent data-test="delete-world">
            <Form
                v-bind="WorldArchiveController.destroy.form([slug, archive.id])"
                :options="{ preserveScroll: true }"
                class="space-y-6"
                @finish="open = false"
                v-slot="{ processing }"
            >
                <DialogHeader class="space-y-3">
                    <DialogTitle
                        >Delete the world saved on
                        {{ formatMoment(archive.created_at) }}?</DialogTitle
                    >
                    <DialogDescription class="space-y-2">
                        <span class="block break-all"
                            >{{ archive.file_name }},
                            {{ formatSize(archive.size) }}</span
                        >
                        <span class="block"
                            >It's removed from world storage for good. This
                            can't be undone.</span
                        >
                        <span
                            v-if="archive.pinned_for"
                            class="block font-medium text-foreground"
                            data-test="delete-world-rollback"
                            >{{
                                archive.start_over
                                    ? `It's the world from before starting over with ${archive.pinned_for}: without it you can't go back.`
                                    : `It's the world from before the update to ${archive.pinned_for}: without it that update can't be rolled back.`
                            }}</span
                        >
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button variant="secondary">Cancel</Button>
                    </DialogClose>
                    <Button
                        type="submit"
                        variant="destructive"
                        :disabled="processing"
                        data-test="confirm-delete-archive"
                        >{{
                            processing ? 'Deleting…' : 'Delete for good'
                        }}</Button
                    >
                </DialogFooter>
            </Form>
        </DialogContent>
    </Dialog>
</template>
