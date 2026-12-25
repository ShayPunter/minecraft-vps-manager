<script setup lang="ts">
import { Form, Head, Link, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import UserController from '@/actions/App/Http/Controllers/Admin/UserController';
import UserFields from '@/components/admin/UserFields.vue';
import CopyAddress from '@/components/CopyAddress.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { edit, index } from '@/routes/admin/users';
import { edit as editSecurity } from '@/routes/security';

const props = defineProps<{
    editing: {
        id: number;
        name: string;
        email: string;
        role: string;
        is_self: boolean;
        awaiting_password: boolean;
        link_expires_at: string | null;
    };
    roles: { value: string; label: string }[];
}>();

defineOptions({
    layout: (page: { editing: { id: number; name: string } }) => ({
        breadcrumbs: [
            { title: 'Users', href: index() },
            { title: page.editing.name, href: edit(page.editing.id) },
        ],
    }),
});

// The link comes once, right after it was made. Kept while this page is open, so a refused
// form doesn't take it away.
const page = usePage();
const newLink = ref<string>();
watch(
    () => page.flash?.passwordLink as string | undefined,
    (link) => (newLink.value = link ?? newLink.value),
    { immediate: true },
);

const expires = computed(() =>
    props.editing.link_expires_at
        ? new Date(props.editing.link_expires_at).toLocaleString(undefined, {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : null,
);
</script>

<template>
    <Head :title="`Edit ${editing.name}`" />

    <div class="flex max-w-xl flex-col gap-6 p-4">
        <Heading :title="`Edit ${editing.name}`" />

        <section
            v-if="newLink"
            class="space-y-3 rounded-xl border border-sidebar-border/70 p-4"
            data-test="new-password-link"
        >
            <Heading
                variant="small"
                :title="`Send this link to ${editing.name}`"
                description="They open it and choose their own password. It works once, and only you see it here now: it can't be shown again."
            />
            <p class="flex flex-wrap items-center gap-1 text-sm">
                <code
                    class="rounded bg-muted px-1 py-0.5 font-mono break-all"
                    data-test="password-link-url"
                    >{{ newLink }}</code
                >
                <CopyAddress
                    :address="newLink"
                    :server-name="editing.name"
                    :label="`Copy the password link of ${editing.name}`"
                />
            </p>
            <p v-if="expires" class="text-sm text-muted-foreground">
                It works until {{ expires }}.
            </p>
        </section>

        <Form
            v-bind="UserController.update.form(editing.id)"
            class="space-y-6"
            v-slot="{ errors, processing }"
        >
            <UserFields
                :errors="errors"
                :roles="roles"
                :name="editing.name"
                :email="editing.email"
                :role="editing.role"
                :role-locked="editing.is_self"
            />

            <div class="flex items-center gap-4">
                <Button :disabled="processing" data-test="save-user"
                    >Save</Button
                >
                <Button variant="ghost" as-child>
                    <Link :href="index()">Cancel</Link>
                </Button>
            </div>
        </Form>

        <section class="space-y-3 border-t pt-6" data-test="password-section">
            <Heading variant="small" title="Password" />
            <p v-if="editing.is_self" class="text-sm text-muted-foreground">
                Change your own password under
                <Link :href="editSecurity()" class="underline"
                    >Settings → Security</Link
                >.
            </p>
            <template v-else>
                <p class="text-sm text-muted-foreground">
                    {{
                        editing.awaiting_password
                            ? `${editing.name} hasn't chosen a password yet, so they can't log in.`
                            : `If ${editing.name} forgot their password, send them a link to choose a new one. The current one works until then.`
                    }}
                    <template v-if="expires && !newLink">
                        The link you made earlier works until {{ expires }}. A
                        new one turns it off.
                    </template>
                </p>
                <Form
                    v-bind="UserController.passwordLink.form(editing.id)"
                    v-slot="{ processing }"
                >
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="processing"
                        data-test="make-password-link"
                        >Make a new link</Button
                    >
                </Form>
            </template>
        </section>
    </div>
</template>
