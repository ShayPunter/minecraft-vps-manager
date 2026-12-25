<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import ServerAnnouncer from '@/components/ServerAnnouncer.vue';
import ServerCard from '@/components/ServerCard.vue';
import StaleNote from '@/components/StaleNote.vue';
import { Button } from '@/components/ui/button';
import { useStableOrder } from '@/composables/useStableOrder';
import { useStartedTitle } from '@/composables/useStartedTitle';
import { useStatusPoll } from '@/composables/useStatusPoll';
import { Toaster } from '@/components/ui/sonner';
import { dashboard, login } from '@/routes';
import type { ServerSummary } from '@/types/servers';

const props = defineProps<{
    servers: ServerSummary[];
}>();

const ordered = useStableOrder(() => props.servers);
const title = useStartedTitle(
    () => props.servers,
    () => 'Minecraft servers',
);
const staleSince = useStatusPoll(
    () => props.servers.map((server) => server.status),
    ['servers'],
);
</script>

<template>
    <Head :title="title" />

    <div
        class="flex min-h-screen flex-col items-center bg-background p-6 text-foreground lg:p-8"
    >
        <header class="flex w-full max-w-3xl items-center justify-between">
            <div class="flex items-center gap-2 font-medium">
                <AppLogoIcon class="size-6 fill-current" />
                <span>{{ $page.props.name }}</span>
            </div>
            <nav>
                <Button v-if="$page.props.auth.user" variant="outline" as-child>
                    <Link :href="dashboard()">Dashboard</Link>
                </Button>
                <Button v-else variant="outline" as-child>
                    <Link :href="login()">Log in</Link>
                </Button>
            </nav>
        </header>

        <main class="mt-16 flex w-full max-w-3xl flex-col gap-8">
            <div class="space-y-2">
                <h1 class="text-3xl font-semibold tracking-tight">
                    Minecraft servers, on when you play
                </h1>
                <p class="max-w-prose text-muted-foreground">
                    Start a server below<template v-if="!$page.props.auth.user"
                        >, or log in for the private ones</template
                    >. It runs on its own cloud machine. It stops by itself when
                    nobody is playing, so it only costs money while people play.
                </p>
            </div>

            <section class="space-y-3" aria-labelledby="servers-heading">
                <h2 id="servers-heading" class="text-lg font-medium">
                    Servers
                </h2>
                <StaleNote :since="staleSince" />
                <ServerAnnouncer :servers="servers" />
                <ul
                    v-if="servers.length > 0"
                    class="grid grid-cols-1 gap-3 sm:grid-cols-2"
                >
                    <ServerCard
                        v-for="server in ordered"
                        :key="server.id"
                        :server="server"
                    />
                </ul>
                <p
                    v-else
                    class="rounded-xl border border-dashed p-6 text-sm text-muted-foreground"
                    data-test="no-public-servers"
                >
                    No public servers yet.
                    <template v-if="!$page.props.auth.user"
                        >Log in if you have an account.</template
                    >
                </p>
            </section>
        </main>

        <!-- The welcome page has no app layout, so it mounts its own (Start answers with a toast). -->
        <Toaster />
    </div>
</template>
