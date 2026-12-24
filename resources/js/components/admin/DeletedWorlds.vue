<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import DeletedWorldController from '@/actions/App/Http/Controllers/Admin/DeletedWorldController';
import Heading from '@/components/Heading.vue';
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
import { formatSize } from '@/lib/utils';
import type { DeletedWorld } from '@/types/servers';

// The worlds of servers deleted with their saved worlds (#6559), until their time is up.

defineProps<{ worlds: DeletedWorld[] }>();

function formatDate(iso: string | null): string {
    return iso ? new Date(iso).toLocaleString() : 'unknown';
}

function formatDay(iso: string): string {
    return new Date(iso).toLocaleDateString();
}
</script>

<template>
    <section class="space-y-4" data-test="deleted-worlds">
        <Heading
            variant="small"
            title="Worlds of deleted servers"
            description="The newest world of a server you deleted with its saved worlds. Restore it as a new server before its day, or it goes for good."
        />

        <p v-if="worlds.length === 0" class="text-sm text-muted-foreground">
            None right now.
        </p>
        <ul v-else class="divide-y rounded-xl border">
            <li
                v-for="world in worlds"
                :key="world.id"
                class="space-y-2 px-4 py-3 text-sm"
                data-test="deleted-world"
            >
                <div>
                    <p class="font-medium">{{ world.server_name }}</p>
                    <p class="text-xs text-muted-foreground">
                        <template v-if="world.label"
                            >{{ world.label }} ·
                        </template>
                        {{ formatSize(world.size) }} · saved
                        {{ formatDate(world.saved_at) }}
                    </p>
                    <p class="text-xs" data-test="deleted-world-day">
                        Goes for good on {{ formatDay(world.delete_after) }}
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Form
                        v-bind="DeletedWorldController.restore.form(world.id)"
                        v-slot="{ processing }"
                    >
                        <Button
                            type="submit"
                            size="sm"
                            :disabled="processing"
                            :aria-label="`Restore ${world.server_name} as a new server`"
                            >Restore as a new server</Button
                        >
                    </Form>
                    <Button variant="outline" size="sm" as-child>
                        <a
                            :href="DeletedWorldController.show.url(world.id)"
                            :aria-label="`Download ${world.server_name}'s world`"
                            download
                            >Download</a
                        >
                    </Button>
                    <Dialog>
                        <DialogTrigger as-child>
                            <Button
                                variant="destructive"
                                size="sm"
                                :aria-label="`Delete ${world.server_name}'s world now`"
                                >Delete now</Button
                            >
                        </DialogTrigger>
                        <DialogContent>
                            <Form
                                v-bind="
                                    DeletedWorldController.destroy.form(
                                        world.id,
                                    )
                                "
                                :options="{ preserveScroll: true }"
                                class="space-y-6"
                                v-slot="{ processing }"
                            >
                                <DialogHeader class="space-y-3">
                                    <DialogTitle
                                        >Delete {{ world.server_name }}'s world
                                        now?</DialogTitle
                                    >
                                    <DialogDescription>
                                        It's removed from world storage at once.
                                        This can't be undone.
                                    </DialogDescription>
                                </DialogHeader>
                                <DialogFooter class="gap-2">
                                    <DialogClose as-child>
                                        <Button variant="secondary"
                                            >Cancel</Button
                                        >
                                    </DialogClose>
                                    <Button
                                        type="submit"
                                        variant="destructive"
                                        :disabled="processing"
                                        data-test="confirm-delete-world"
                                        >Delete for good</Button
                                    >
                                </DialogFooter>
                            </Form>
                        </DialogContent>
                    </Dialog>
                </div>
            </li>
        </ul>
    </section>
</template>
