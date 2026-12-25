<script setup lang="ts">
import SharedServerController from '@/actions/App/Http/Controllers/SharedServerController';
import TextLink from '@/components/TextLink.vue';
import { login } from '@/routes';
import type { ServerSummary } from '@/types/servers';

/** Why Start can't work right now, by the button (#6742), and how a guest gets around it. */
defineProps<{
    blocked: NonNullable<ServerSummary['start_blocked']>;
    /** On a share page: logging in comes back to it. */
    shareToken?: string;
}>();
</script>

<template>
    <p class="text-sm text-muted-foreground" data-test="start-blocked">
        {{ blocked.reason }}
        <template v-if="blocked.login">
            <TextLink
                :href="
                    shareToken
                        ? SharedServerController.login(shareToken)
                        : login()
                "
                >Log in</TextLink
            >
            to start it, or ask
            {{ shareToken ? 'the person who shared it' : 'an admin' }}.
        </template>
    </p>
</template>
