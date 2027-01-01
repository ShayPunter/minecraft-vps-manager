<script setup lang="ts">
import { Form, Head, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import EmailChangeController from '@/actions/App/Http/Controllers/Settings/EmailChangeController';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import DeleteUser from '@/components/DeleteUser.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { edit } from '@/routes/profile';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Profile settings',
                href: edit(),
            },
        ],
    },
});

defineProps<{
    newEmail: string | null;
}>();

const page = usePage();
const user = computed(() => page.props.auth.user);

// Card 5532: a new email address needs the current password.
const email = ref(user.value.email);
const changesEmail = computed(() => email.value !== user.value.email);
</script>

<template>
    <Head title="Profile settings" />

    <div class="flex flex-col space-y-6">
        <Heading
            variant="small"
            title="Profile"
            description="Update your name and email address"
        />

        <Form
            v-bind="ProfileController.update.form()"
            class="space-y-6"
            @success="email = user.email"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-2">
                <Label for="name">Name</Label>
                <Input
                    id="name"
                    class="mt-1 block w-full"
                    name="name"
                    :default-value="user.name"
                    required
                    autocomplete="name"
                    placeholder="Full name"
                />
                <InputError class="mt-2" :message="errors.name" />
            </div>

            <div class="grid gap-2">
                <Label for="email">Email address</Label>
                <Input
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    name="email"
                    v-model="email"
                    required
                    autocomplete="username"
                    placeholder="Email address"
                />
                <InputError class="mt-2" :message="errors.email" />
            </div>

            <div v-if="changesEmail" class="grid gap-2">
                <Label for="current_password">Current password</Label>
                <Input
                    id="current_password"
                    type="password"
                    class="mt-1 block w-full"
                    name="current_password"
                    required
                    autocomplete="current-password"
                    placeholder="Current password"
                />
                <p class="text-sm text-muted-foreground">
                    We'll send a link to the new address. Until you open it, you
                    keep logging in with {{ user.email }}.
                </p>
                <InputError class="mt-2" :message="errors.current_password" />
            </div>

            <div class="flex items-center gap-4">
                <Button :disabled="processing" data-test="update-profile-button"
                    >Save</Button
                >
            </div>
        </Form>

        <div
            v-if="newEmail"
            class="space-y-3 rounded-lg border p-4 text-sm"
            data-test="new-email"
        >
            <p>
                To switch to <strong class="break-all">{{ newEmail }}</strong
                >, open the link we sent there. It works for 24 hours, in a
                browser where you're logged in.
            </p>
            <Form
                v-bind="EmailChangeController.destroy.form()"
                v-slot="{ processing }"
            >
                <Button
                    type="submit"
                    variant="outline"
                    size="sm"
                    :disabled="processing"
                    >Keep {{ user.email }}</Button
                >
            </Form>
        </div>
    </div>

    <DeleteUser />
</template>
