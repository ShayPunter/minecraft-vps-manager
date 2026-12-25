<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type RoleOption = { value: string; label: string };

withDefaults(
    defineProps<{
        errors: Record<string, string | undefined>;
        roles: RoleOption[];
        name?: string;
        email?: string;
        role?: string;
        roleLocked?: boolean;
    }>(),
    {
        name: '',
        email: '',
        role: 'player',
        roleLocked: false,
    },
);
</script>

<template>
    <div class="grid gap-2">
        <Label for="name">Name</Label>
        <Input
            id="name"
            name="name"
            :default-value="name"
            required
            autocomplete="off"
        />
        <InputError :message="errors.name" />
    </div>

    <div class="grid gap-2">
        <Label for="email">Email address</Label>
        <Input
            id="email"
            type="email"
            name="email"
            :default-value="email"
            required
            autocomplete="off"
        />
        <InputError :message="errors.email" />
    </div>

    <div class="grid gap-2">
        <Label for="role">Role</Label>
        <!-- :selected on the options, not :value on the select: Vue sets the value before the options exist. -->
        <select
            id="role"
            name="role"
            class="h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:opacity-50 dark:bg-input/30"
            :disabled="roleLocked"
        >
            <option
                v-for="option in roles"
                :key="option.value"
                :value="option.value"
                :selected="option.value === role"
            >
                {{ option.label }}
            </option>
        </select>
        <!-- A disabled select isn't submitted: send the locked value instead. -->
        <input v-if="roleLocked" type="hidden" name="role" :value="role" />
        <p v-if="roleLocked" class="text-sm text-muted-foreground">
            You can't remove your own admin role.
        </p>
        <InputError :message="errors.role" />
    </div>
</template>
