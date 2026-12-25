<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { useTemplateRef } from 'vue';
import BootEstimateNote from '@/components/BootEstimateNote.vue';
import HowToJoin from '@/components/HowToJoin.vue';
import ReadyNotice from '@/components/ReadyNotice.vue';
import ServerDescription from '@/components/ServerDescription.vue';
import ServerStatusBadge from '@/components/ServerStatusBadge.vue';
import ServerStatusLine from '@/components/ServerStatusLine.vue';
import StartBlocked from '@/components/StartBlocked.vue';
import StopServerButton from '@/components/StopServerButton.vue';
import { Button } from '@/components/ui/button';
import SharedServerController from '@/actions/App/Http/Controllers/SharedServerController';
import { useActionFocus } from '@/composables/useActionFocus';
import { serverActionErrors } from '@/lib/serverActions';
import { rememberStart } from '@/composables/useStartedTitle';
import { start } from '@/routes/servers';
import type { ServerSummary } from '@/types/servers';

defineProps<{
    server: ServerSummary;
    /** On a share page (#5462): Start goes through the link. */
    shareToken?: string;
}>();

useActionFocus(useTemplateRef<HTMLElement>('card'));
</script>

<template>
    <li
        ref="card"
        tabindex="-1"
        class="flex min-w-0 flex-col gap-3 rounded-xl border p-4 outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
        :data-test="`server-${server.slug}`"
    >
        <!-- Wraps when the text is large, so the status is never cut off (#6764). -->
        <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-2">
            <div class="flex max-w-full min-w-0 items-start gap-3">
                <img
                    v-if="server.icon_url"
                    :src="server.icon_url"
                    alt=""
                    class="size-10 rounded-md object-cover"
                />
                <p class="min-w-0 font-medium [overflow-wrap:anywhere]">
                    {{ server.name }}
                </p>
            </div>
            <ServerStatusBadge :server="server" />
        </div>

        <ServerDescription
            v-if="server.description"
            :text="server.description"
        />

        <p class="text-sm" data-test="server-game">{{ server.game.label }}</p>

        <HowToJoin :server="server" />

        <ServerStatusLine :server="server" log />

        <ReadyNotice :server="server" />

        <p
            v-if="server.dns_error"
            class="text-sm text-amber-700 dark:text-amber-400"
            data-test="server-dns-error"
        >
            No name for this server: {{ server.dns_error }}
        </p>

        <p
            v-if="server.location_note"
            class="text-sm text-muted-foreground"
            data-test="server-location-note"
        >
            {{ server.location_note }}
        </p>

        <Form
            v-if="server.can_start"
            v-bind="{
                ...(shareToken
                    ? SharedServerController.start.form(shareToken)
                    : start.form(server.slug)),
                ...serverActionErrors,
            }"
            :on-success="() => rememberStart(server.slug)"
            :options="{ preserveScroll: true }"
            v-slot="{ processing }"
        >
            <Button
                type="submit"
                size="sm"
                class="max-md:h-11 max-md:px-5"
                data-server-action
                :disabled="processing || server.start_blocked !== null"
                :aria-label="`Start ${server.name}`"
                >Start</Button
            >
            <span
                v-if="
                    (server.typical_boot_seconds !== null ||
                        server.installs_pack) &&
                    server.start_blocked === null
                "
                class="ml-3 text-sm text-muted-foreground"
                data-test="server-boot-estimate"
                ><BootEstimateNote :server="server"
            /></span>
        </Form>

        <StartBlocked
            v-if="server.start_blocked"
            :blocked="server.start_blocked"
            :share-token="shareToken"
        />

        <div v-if="server.can_stop">
            <StopServerButton :server="server" />
        </div>
    </li>
</template>
