<script setup lang="ts">
import { computed } from 'vue';
import CopyAddress from '@/components/CopyAddress.vue';
import type { ServerSummary } from '@/types/servers';

/** The address, and how to use it for someone who has never joined by address (#6735). */
const props = defineProps<{
    server: ServerSummary;
}>();

const steps = computed(() => {
    const { kind, pack, version } = props.server.game;
    const open = (extra = '') =>
        `Open Minecraft Java Edition${version === null ? '' : ` ${version}`}${extra}.`;
    const first = {
        pack: [
            pack === null
                ? 'Install the modpack first. An admin can tell you which one.'
                : `Install the modpack ${pack} first.`,
            'Open Minecraft Java Edition with that modpack.',
        ],
        custom: [open(', in the version an admin tells you')],
        fabric: [open('. Ask an admin whether you need any mods')],
        paper: [open()],
        vanilla: [open()],
    }[kind];

    return [
        ...first,
        'Choose Multiplayer, then Add Server.',
        'Paste the address and press Done.',
        'Pick the server in the list and press Join Server.',
    ];
});
</script>

<template>
    <div v-if="server.address" class="space-y-2 text-sm">
        <p data-test="server-address">
            Connect to
            <code
                class="rounded bg-muted px-1 py-0.5 font-mono [overflow-wrap:anywhere]"
                >{{ server.address }}</code
            >
            <CopyAddress
                :address="server.address"
                :server-name="server.name"
                class="ml-1"
            />
        </p>
        <details data-test="how-to-join">
            <summary class="w-fit cursor-pointer underline underline-offset-4">
                How to join
            </summary>
            <ol class="mt-2 list-decimal space-y-1 pl-5">
                <li v-for="step in steps" :key="step">{{ step }}</li>
            </ol>
        </details>
    </div>
    <p
        v-if="server.whitelist"
        class="text-sm text-muted-foreground"
        data-test="server-whitelist"
    >
        Only invited players can join. Ask an admin to add your Minecraft name.
    </p>
</template>
