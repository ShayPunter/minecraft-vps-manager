<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import SharedServerController from '@/actions/App/Http/Controllers/SharedServerController';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import ServerAnnouncer from '@/components/ServerAnnouncer.vue';
import ServerCard from '@/components/ServerCard.vue';
import StaleNote from '@/components/StaleNote.vue';
import { Button } from '@/components/ui/button';
import { Toaster } from '@/components/ui/sonner';
import { useStartedTitle } from '@/composables/useStartedTitle';
import { useStatusPoll } from '@/composables/useStatusPoll';
import type { ServerSummary } from '@/types/servers';

// A link-only server's share page (#5462): this one server, for anyone with the link.
const props = defineProps<{
    server: ServerSummary;
    token: string;
}>();

const title = useStartedTitle(
    () => [props.server],
    () => props.server.name,
);
const staleSince = useStatusPoll(() => [props.server.status], ['server']);
</script>

<template>
    <Head :title="title">
        <meta name="robots" content="noindex, nofollow" />
    </Head>

    <div
        class="flex min-h-screen flex-col items-center bg-background p-6 text-foreground lg:p-8"
    >
        <header class="flex w-full max-w-xl items-center justify-between gap-2">
            <div class="flex items-center gap-2 font-medium">
                <AppLogoIcon class="size-6 fill-current" />
                <span>{{ $page.props.name }}</span>
            </div>
            <!-- Comes back to this page (#6742). -->
            <Button v-if="!$page.props.auth.user" variant="outline" as-child>
                <Link :href="SharedServerController.login(token)">Log in</Link>
            </Button>
        </header>

        <main class="mt-16 flex w-full max-w-xl flex-col gap-6">
            <div class="space-y-2">
                <h1 class="text-2xl font-semibold tracking-tight">
                    {{ server.name }}
                </h1>
                <p class="text-muted-foreground">
                    Someone shared this server with you. Start it below: it runs
                    on its own cloud machine and shuts down after
                    {{ server.idle_minutes }} minutes with nobody online. Keep
                    the link to yourselves: anyone who has it can start it.
                </p>
            </div>

            <StaleNote :since="staleSince" />
            <ServerAnnouncer :servers="[server]" />

            <ul>
                <ServerCard :server="server" :share-token="token" />
            </ul>
        </main>

        <!-- No app layout here either, so it mounts its own (Start answers with a toast). -->
        <Toaster />
    </div>
</template>
