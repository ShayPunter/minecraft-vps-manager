<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ServerController from '@/actions/App/Http/Controllers/Admin/ServerController';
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
import { serverActionErrors } from '@/lib/serverActions';
import { stop } from '@/routes/servers';
import type { ServerSummary } from '@/types/servers';

/**
 * Stop, on the cards and in Admin → Servers. It asks first when people are playing, or when
 * the app doesn't know whether they are (#6734): a slip would throw everyone out, and getting
 * back takes a full new start.
 */
const props = defineProps<{
    server: ServerSummary;
    /** Admin → Servers posts to its own route. */
    admin?: boolean;
}>();

const open = ref(false);

const action = computed(() =>
    props.admin
        ? ServerController.stop.form(props.server.slug)
        : stop.form(props.server.slug),
);

const asks = computed(
    () => props.server.status === 'online' && props.server.players_online !== 0,
);

const who = computed(() => {
    const players = props.server.players_online;

    if (players === null) {
        return "The app can't tell whether anyone is playing. Anyone who is will be disconnected.";
    }

    return players === 1
        ? '1 person is playing and will be disconnected.'
        : `${players} people are playing and will be disconnected.`;
});

const label = computed(() =>
    props.server.status === 'stop_failed' ? 'Retry stop' : 'Stop',
);
</script>

<template>
    <Dialog v-if="asks || open" v-model:open="open">
        <DialogTrigger as-child>
            <Button
                variant="outline"
                size="sm"
                class="max-md:h-11 max-md:px-5"
                data-server-action
                :aria-label="`${label} ${server.name}`"
                >{{ label }}</Button
            >
        </DialogTrigger>
        <DialogContent :show-close-button="false" data-test="confirm-stop">
            <DialogHeader class="space-y-3">
                <DialogTitle>Stop {{ server.name }}?</DialogTitle>
                <DialogDescription>
                    {{ who }} The world is saved first.
                </DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2">
                <!-- First, so it has the focus: Enter by mistake keeps the server on. -->
                <DialogClose as-child>
                    <Button variant="secondary">Keep playing</Button>
                </DialogClose>
                <Form
                    v-bind="{ ...action, ...serverActionErrors }"
                    :options="{ preserveScroll: true }"
                    :on-finish="() => (open = false)"
                    v-slot="{ processing }"
                >
                    <Button
                        type="submit"
                        variant="destructive"
                        class="w-full"
                        :disabled="processing"
                        >Stop server</Button
                    >
                </Form>
            </DialogFooter>
        </DialogContent>
    </Dialog>
    <Form
        v-else
        v-bind="{ ...action, ...serverActionErrors }"
        :options="{ preserveScroll: true }"
        v-slot="{ processing }"
    >
        <Button
            type="submit"
            variant="outline"
            size="sm"
            class="max-md:h-11 max-md:px-5"
            data-server-action
            :disabled="processing"
            :aria-label="`${label} ${server.name}`"
            >{{ label }}</Button
        >
    </Form>
</template>
