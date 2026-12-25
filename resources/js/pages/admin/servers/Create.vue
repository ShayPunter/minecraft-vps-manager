<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import { nextTick } from 'vue';
import ServerController from '@/actions/App/Http/Controllers/Admin/ServerController';
import ServerConfigFields from '@/components/admin/ServerConfigFields.vue';
import ServerFields from '@/components/admin/ServerFields.vue';
import StorageProblem from '@/components/admin/StorageProblem.vue';
import Heading from '@/components/Heading.vue';
import LeaveDialog from '@/components/LeaveDialog.vue';
import { Button } from '@/components/ui/button';
import { useUnsavedForm } from '@/composables/useUnsavedForm';
import { focusFirstError, problemCount } from '@/lib/formErrors';
import { create, index } from '@/routes/admin/servers';
import type {
    BootTimeouts,
    GuestStartLimits,
    ServerCatalog,
    ServerConfig,
    SoftwareOptions,
} from '@/types/servers';

defineProps<{
    storageProblem: string | null;
    catalog: ServerCatalog;
    javaVersions: number[];
    software: SoftwareOptions;
    config: ServerConfig;
    guestStarts: GuestStartLimits;
    bootTimeouts: BootTimeouts;
    dnsDomain: string | null;
    wakerAddress: string | null;
}>();

const { unsaved } = useUnsavedForm(
    'server-form',
    "The new server isn't created yet.",
);

// A refused server (#6748): the mistake can be far above or below the button, so go to it.
async function showFirstError(errors: Record<string, string>): Promise<void> {
    await nextTick();
    focusFirstError(document.getElementById('server-form'), errors);
}

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Servers', href: index() },
            { title: 'New server', href: create() },
        ],
    },
});
</script>

<template>
    <Head title="New server" />

    <div class="flex max-w-xl flex-col gap-6 p-4">
        <Heading
            title="New server"
            description="Nothing is created at Hetzner until someone presses Start."
        />
        <StorageProblem :problem="storageProblem" />

        <Form
            v-bind="ServerController.store.form()"
            id="server-form"
            class="space-y-6"
            novalidate
            :options="{ preserveScroll: 'errors' }"
            @error="showFirstError"
            v-slot="{ errors, processing }"
        >
            <ServerFields
                :errors="errors"
                :catalog="catalog"
                :java-versions="javaVersions"
                :software="software"
                :dns-domain="dnsDomain"
                :waker-address="wakerAddress"
                :guest-starts="guestStarts"
                :boot-timeouts="bootTimeouts"
            />
            <ServerConfigFields :errors="errors" :config="config" />

            <div class="flex flex-wrap items-center gap-4">
                <Button :disabled="processing" data-test="save-server"
                    >Create server</Button
                >
                <Button variant="ghost" as-child>
                    <Link :href="index()">Cancel</Link>
                </Button>
                <span
                    v-if="unsaved && Object.keys(errors).length === 0"
                    class="text-sm text-muted-foreground"
                    data-test="form-unsaved"
                    >Unsaved changes</span
                >
                <p
                    v-if="Object.keys(errors).length > 0"
                    class="text-sm text-destructive"
                    role="alert"
                    data-test="form-problems"
                >
                    Not created: {{ problemCount(errors) }} above
                </p>
            </div>
        </Form>
        <LeaveDialog />
    </div>
</template>
