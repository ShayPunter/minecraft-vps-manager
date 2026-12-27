<script setup lang="ts">
import { Form, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import VersionUpdateController from '@/actions/App/Http/Controllers/Admin/VersionUpdateController';
import InputError from '@/components/InputError.vue';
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
import type { ServerRollback } from '@/types/servers';

// Back to the world from before an update (#6115) or a start over (#6571).

defineProps<{
    slug: string;
    name: string;
    rollback: ServerRollback;
    serverRunning: boolean;
}>();

const page = usePage();
const errors = computed(
    () => (page.props.errors ?? {}) as Record<string, string | undefined>,
);

function formatDate(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString() : '';
}
</script>

<template>
    <div class="space-y-2">
        <Dialog>
            <DialogTrigger as-child>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="serverRunning"
                    data-test="rollback"
                    >Roll back to before
                    {{
                        rollback.start_over
                            ? `starting over with ${rollback.update_to}`
                            : rollback.update_to
                    }}</Button
                >
            </DialogTrigger>
            <DialogContent>
                <Form
                    v-bind="VersionUpdateController.rollback.form(slug)"
                    :options="{ preserveScroll: true }"
                    class="space-y-6"
                    v-slot="{ processing }"
                >
                    <DialogHeader class="space-y-3">
                        <DialogTitle
                            >Go back to {{ rollback.version }}?</DialogTitle
                        >
                        <DialogDescription>
                            {{ name }} goes back to the world saved on
                            {{ formatDate(rollback.saved_at) }}. The world as it
                            is now is kept: switch back to it under World.
                            <template v-if="rollback.drops_edits"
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
                            variant="destructive"
                            :disabled="processing"
                            data-test="confirm-rollback"
                            >Roll back</Button
                        >
                    </DialogFooter>
                </Form>
            </DialogContent>
        </Dialog>
        <p class="text-sm text-muted-foreground">
            Back to {{ rollback.version }} and the world saved on
            {{ formatDate(rollback.saved_at) }}. The world as it is now is kept.
            <template v-if="serverRunning">Stop the server first.</template>
        </p>
        <InputError :message="errors.rollback" />
    </div>
</template>
