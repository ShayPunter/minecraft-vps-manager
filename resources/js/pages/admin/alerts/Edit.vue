<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import AlertController from '@/actions/App/Http/Controllers/Admin/AlertController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { edit } from '@/routes/admin/alerts';

// Where alerts go (#6545). The saved address never comes back to the page, only its host.

defineProps<{
    webhook: {
        source: 'page' | 'env' | null;
        host: string | null;
        updated_at: string | null;
    };
    mail: { to: string[]; delivers: boolean };
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Alerts', href: edit() }],
    },
});

// In the script, not the template: vue-tsc 3.3.13 misreports templates with https:// attributes.
const placeholder = 'https://discord.com/api/webhooks/…';
</script>

<template>
    <Head title="Alerts" />

    <div class="flex max-w-xl flex-col gap-6 p-4">
        <Heading
            title="Alerts"
            description="Sent when something needs you: a server that didn't start, a world that couldn't be saved, a VPS that's been running for hours."
        />

        <div
            class="space-y-1 rounded-xl border border-sidebar-border/70 p-4 text-sm"
            data-test="alerts-status"
        >
            <p>
                Mail:
                <template v-if="mail.delivers">{{
                    mail.to.join(', ')
                }}</template>
                <template v-else
                    >not sent, because the app has no mailer set up</template
                >
            </p>
            <p data-test="webhook-status">
                Webhook:
                <template v-if="webhook.source === null">none</template>
                <template v-else-if="webhook.host === null"
                    >the saved address can't be read any more. Paste it
                    again.</template
                >
                <template v-else
                    ><span class="font-mono">{{ webhook.host }}</span>
                    <template v-if="webhook.source === 'env'">
                        (from the app's environment settings)</template
                    ></template
                >
            </p>
        </div>

        <Form
            v-bind="AlertController.update.form()"
            :options="{ preserveScroll: true }"
            reset-on-success
            class="space-y-3"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-2">
                <Label for="webhook_url">Webhook address</Label>
                <Input
                    id="webhook_url"
                    name="webhook_url"
                    type="password"
                    autocomplete="off"
                    :placeholder="
                        webhook.source === 'page'
                            ? 'Saved: paste another one to replace it'
                            : placeholder
                    "
                    required
                />
                <p class="text-sm text-muted-foreground">
                    In Discord: the channel's settings → Integrations →
                    Webhooks. Any other https address gets a JSON body with
                    <span class="font-mono">title</span>,
                    <span class="font-mono">message</span>,
                    <span class="font-mono">server</span> and
                    <span class="font-mono">time</span>. It's stored encrypted
                    and never shown again.
                </p>
                <InputError :message="errors.webhook_url" />
            </div>
            <Button
                type="submit"
                :disabled="processing"
                data-test="save-webhook"
                >Save</Button
            >
        </Form>

        <div
            v-if="webhook.source !== null"
            class="flex flex-wrap items-start gap-3 border-t pt-6"
        >
            <Form
                v-bind="AlertController.test.form()"
                :options="{ preserveScroll: true }"
                class="space-y-2"
                v-slot="{ errors, processing }"
            >
                <Button
                    type="submit"
                    variant="outline"
                    :disabled="processing"
                    data-test="test-webhook"
                    >{{ processing ? 'Sending…' : 'Send a test alert' }}</Button
                >
                <InputError :message="errors.test" data-test="test-error" />
            </Form>
            <Form
                v-if="webhook.source === 'page'"
                v-bind="AlertController.destroy.form()"
                :options="{ preserveScroll: true }"
                v-slot="{ processing }"
            >
                <Button
                    type="submit"
                    variant="ghost"
                    :disabled="processing"
                    data-test="remove-webhook"
                    >Remove the webhook</Button
                >
            </Form>
        </div>
    </div>
</template>
