<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import { store } from '@/routes/password-link';

defineOptions({
    layout: (page: { account: { name: string } | null }) =>
        page.account
            ? {
                  title: `Hi ${page.account.name}, choose your password`,
                  description: "You'll log in with this email and password",
              }
            : {
                  title: "This link doesn't work",
                  description:
                      "It was already used, it's too old, or there is a newer one",
              },
});

defineProps<{
    token: string;
    account: { name: string; email: string } | null;
    signedInAs: string | null;
    passwordRules: string;
    passwordHint: string;
}>();
</script>

<template>
    <div v-if="!account" class="space-y-4 text-center text-sm">
        <Head title="This link doesn't work" />
        <p data-test="link-refused">
            Ask the person who sent it to you for a new link.
        </p>
        <p>
            Already chose a password?
            <TextLink :href="login()">Log in</TextLink>
        </p>
    </div>

    <Form
        v-else
        v-bind="store.form(token)"
        :reset-on-error="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
    >
        <Head title="Choose your password" />
        <div class="grid gap-6">
            <p
                v-if="signedInAs"
                class="text-sm text-muted-foreground"
                data-test="signed-in-as"
            >
                You're logged in as {{ signedInAs }} now. Saving a password here
                logs you out and in as {{ account.email }}.
            </p>

            <div class="grid gap-2">
                <Label for="email">Email address</Label>
                <Input
                    id="email"
                    type="email"
                    autocomplete="username"
                    :default-value="account.email"
                    readonly
                />
            </div>

            <div class="grid gap-2">
                <Label for="password">Password</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    autocomplete="new-password"
                    required
                    autofocus
                    :passwordrules="passwordRules"
                    aria-describedby="password-hint"
                />
                <p
                    id="password-hint"
                    class="text-sm text-muted-foreground"
                    data-test="password-hint"
                >
                    {{ passwordHint }}
                </p>
                <InputError :message="errors.password" />
            </div>

            <div class="grid gap-2">
                <Label for="password_confirmation">Confirm password</Label>
                <PasswordInput
                    id="password_confirmation"
                    name="password_confirmation"
                    autocomplete="new-password"
                    required
                    :passwordrules="passwordRules"
                />
                <InputError :message="errors.password_confirmation" />
            </div>

            <Button
                type="submit"
                class="w-full"
                :disabled="processing"
                data-test="save-password"
            >
                <Spinner v-if="processing" />
                Save and log in
            </Button>
        </div>
    </Form>
</template>
