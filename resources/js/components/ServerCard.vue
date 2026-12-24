<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import BootEstimateNote from '@/components/BootEstimateNote.vue';
import CopyAddress from '@/components/CopyAddress.vue';
import ServerStatusBadge from '@/components/ServerStatusBadge.vue';
import ServerStatusLine from '@/components/ServerStatusLine.vue';
import StartBlocked from '@/components/StartBlocked.vue';
import StopServerButton from '@/components/StopServerButton.vue';
import { Button } from '@/components/ui/button';
import SharedServerController from '@/actions/App/Http/Controllers/SharedServerController';
import { serverActionErrors } from '@/lib/serverActions';
import { start } from '@/routes/servers';
import type { ServerSummary } from '@/types/servers';

defineProps<{
    server: ServerSummary;
    /** On a share page (#5462): Start goes through the link. */
    shareToken?: string;
}>();
</script>

<template>
    <li
        class="flex flex-col gap-3 rounded-xl border p-4"
        :data-test="`server-${server.slug}`"
    >
        <div class="flex items-start gap-3">
            <img
                v-if="server.icon_url"
                :src="server.icon_url"
                alt=""
                class="size-10 rounded-md object-cover"
            />
            <div class="min-w-0 flex-1">
                <p class="font-medium">{{ server.name }}</p>
                <p
                    v-if="server.description"
                    class="text-sm text-muted-foreground"
                >
                    {{ server.description }}
                </p>
            </div>
            <ServerStatusBadge :server="server" />
        </div>

        <p v-if="server.address" class="text-sm" data-test="server-address">
            Connect to
            <code class="rounded bg-muted px-1 py-0.5 font-mono">{{
                server.address
            }}</code>
            <CopyAddress
                :address="server.address"
                :server-name="server.name"
                class="ml-1"
            />
        </p>
        <ServerStatusLine :server="server" log />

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
            :options="{ preserveScroll: true }"
            v-slot="{ processing }"
        >
            <Button
                type="submit"
                size="sm"
                :disabled="processing || server.start_blocked !== null"
                :aria-label="`Start ${server.name}`"
                >Start</Button
            >
            <span
                v-if="
                    server.typical_boot_seconds !== null &&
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
