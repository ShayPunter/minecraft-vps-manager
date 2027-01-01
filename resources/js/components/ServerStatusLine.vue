<script setup lang="ts">
import { computed } from 'vue';
import ServerLogController from '@/actions/App/Http/Controllers/Admin/ServerLogController';
import BootEstimateNote from '@/components/BootEstimateNote.vue';
import IdleStopNote from '@/components/IdleStopNote.vue';
import { latestStopText, stoppedText } from '@/lib/stopped';
import type { ServerSummary } from '@/types/servers';

/**
 * What's going on with a server, under its badge, the same on every page (#6740): who's on,
 * how far a start is, why it stopped, what went wrong.
 */
const props = defineProps<{
    server: ServerSummary;
    /** Link to the log for admins; Admin → Servers has its own button. */
    log?: boolean;
}>();

const starting = computed(() =>
    ['provisioning', 'booting', 'starting'].includes(props.server.status),
);
const stopped = computed(() => stoppedText(props.server));
const latestStop = computed(() => latestStopText(props.server));
const showLog = computed(
    () =>
        props.log &&
        props.server.can_view_log &&
        (props.server.status !== 'stopped' || props.server.error !== null),
);
</script>

<template>
    <!-- Hidden when there's nothing to say, so it takes no gap. -->
    <div class="space-y-1 empty:hidden">
        <p
            v-if="server.status === 'online'"
            class="text-sm text-muted-foreground"
            data-test="server-players"
        >
            <template v-if="server.health === 'restarting'"
                >Minecraft is coming back after a crash. Join again once it's
                up.</template
            >
            <template v-else-if="server.health === 'not_responding'"
                >Minecraft isn't answering. If it doesn't come back in a few
                minutes, it's restarted.</template
            >
            <IdleStopNote v-else :server="server" />
            <span
                v-if="latestStop"
                class="block"
                data-test="server-latest-stop"
                >{{ latestStop }}</span
            >
        </p>
        <p
            v-else-if="starting || server.status === 'stopping'"
            class="text-sm text-muted-foreground"
            data-test="server-progress"
        >
            <template v-if="server.progress">{{
                `${server.progress} `
            }}</template>
            <template v-if="starting"
                ><span data-test="server-boot-left"
                    ><BootEstimateNote :server="server"
                /></span>
                You can close this page, it keeps going.</template
            >
            <template v-else
                >This takes a few minutes. The page updates by itself.</template
            >
        </p>
        <p
            v-else-if="stopped"
            class="text-sm text-muted-foreground"
            data-test="server-stopped"
        >
            {{ stopped }}
        </p>

        <p
            v-if="server.error"
            class="text-sm break-words text-destructive"
            data-test="server-error"
        >
            <template v-if="server.error_label"
                >{{ server.error_label }}: </template
            >{{ server.error }}
        </p>

        <p v-if="showLog" class="text-sm text-muted-foreground">
            <a
                :href="ServerLogController.show.url(server.slug)"
                class="underline"
                data-test="server-log-link"
                >{{ server.status === 'stopped' ? 'Log' : 'Live log' }}</a
            >
        </p>
    </div>
</template>
