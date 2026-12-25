<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import ServerAnnouncer from '@/components/ServerAnnouncer.vue';
import ServerCard from '@/components/ServerCard.vue';
import StaleNote from '@/components/StaleNote.vue';
import { Button } from '@/components/ui/button';
import { useStableOrder } from '@/composables/useStableOrder';
import { useStartedTitle } from '@/composables/useStartedTitle';
import { useStatusPoll } from '@/composables/useStatusPoll';
import { dashboard } from '@/routes';
import { create as newServer } from '@/routes/admin/servers';
import type { ServerSummary } from '@/types/servers';

const props = defineProps<{
    servers: ServerSummary[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Dashboard',
                href: dashboard(),
            },
        ],
    },
});

const page = usePage();
const user = computed(() => page.props.auth.user);

// Statuses move on server side; reload just the list (every 5 s while one is moving).
const ordered = useStableOrder(() => props.servers);
const title = useStartedTitle(
    () => props.servers,
    () => 'Dashboard',
);
const staleSince = useStatusPoll(
    () => props.servers.map((server) => server.status),
    ['servers'],
);
</script>

<template>
    <Head :title="title" />

    <div class="flex h-full w-full max-w-6xl flex-1 flex-col gap-6 p-4">
        <Heading
            :title="`Hi ${user.name}`"
            description="Start a Minecraft server here. It stops by itself when nobody is playing."
        />

        <StaleNote :since="staleSince" />
        <ServerAnnouncer :servers="servers" />

        <ul
            v-if="servers.length > 0"
            class="grid grid-cols-1 gap-3 md:grid-cols-2 2xl:grid-cols-3"
        >
            <ServerCard
                v-for="server in ordered"
                :key="server.id"
                :server="server"
            />
        </ul>
        <div
            v-else
            class="rounded-xl border border-dashed border-sidebar-border/70 p-8 text-center text-sm text-muted-foreground"
            data-test="no-servers"
        >
            <template v-if="page.props.auth.isAdmin">
                <p>No servers yet.</p>
                <Button as-child class="mt-4">
                    <Link :href="newServer()">New server</Link>
                </Button>
            </template>
            <template v-else>No servers yet. An admin adds them.</template>
        </div>
    </div>
</template>
