<script setup lang="ts">
import { Form, Head, Link } from '@inertiajs/vue3';
import UserController from '@/actions/App/Http/Controllers/Admin/UserController';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { quietDelete } from '@/lib/utils';
import { create, edit, index } from '@/routes/admin/users';

type AdminUser = {
    id: number;
    name: string;
    email: string;
    role: 'admin' | 'player';
    role_label: string;
    two_factor: boolean;
    awaiting_password: boolean;
    created_at: string | null;
    can_delete: boolean;
};

defineProps<{
    users: AdminUser[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Users', href: index() }],
    },
});
</script>

<template>
    <Head title="Users" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                title="Users"
                description="Sign-up is off: everyone who can log in has an account made here."
            />
            <Button as-child data-test="new-user">
                <Link :href="create()">New user</Link>
            </Button>
        </div>

        <div class="overflow-x-auto rounded-xl border border-sidebar-border/70">
            <!-- A table when it fits, else (below lg) a card per row (#6739). -->
            <table
                class="block w-full text-left text-sm lg:table"
                data-test="users-table"
            >
                <thead
                    class="hidden border-b bg-muted/40 text-muted-foreground lg:table-header-group"
                >
                    <tr>
                        <th class="px-4 py-2 font-medium">Name</th>
                        <th class="px-4 py-2 font-medium">Email</th>
                        <th class="px-4 py-2 font-medium">Role</th>
                        <th class="px-4 py-2 font-medium">2FA</th>
                        <th class="px-4 py-2 font-medium">
                            <span class="sr-only">Actions</span>
                        </th>
                    </tr>
                </thead>
                <tbody class="block lg:table-row-group">
                    <tr
                        v-for="user in users"
                        :key="user.id"
                        class="block space-y-2 border-b p-4 last:border-0 lg:table-row lg:p-0"
                        :data-test="`user-row-${user.email}`"
                    >
                        <td
                            class="block font-medium lg:table-cell lg:px-4 lg:py-2"
                        >
                            <Link
                                :href="edit(user.id)"
                                class="hover:underline"
                                >{{ user.name }}</Link
                            >
                        </td>
                        <td
                            class="block break-all lg:table-cell lg:px-4 lg:py-2"
                        >
                            {{ user.email }}
                        </td>
                        <td class="block lg:table-cell lg:px-4 lg:py-2">
                            <Badge
                                :variant="
                                    user.role === 'admin'
                                        ? 'default'
                                        : 'secondary'
                                "
                                >{{ user.role_label }}</Badge
                            >
                            <Badge
                                v-if="user.awaiting_password"
                                variant="outline"
                                class="ml-2"
                                data-test="awaiting-password"
                                >No password yet</Badge
                            >
                        </td>
                        <td
                            class="block text-muted-foreground lg:table-cell lg:px-4 lg:py-2"
                        >
                            <span class="lg:hidden">2FA: </span
                            >{{ user.two_factor ? 'On' : 'Off' }}
                        </td>
                        <td class="block lg:table-cell lg:px-4 lg:py-2">
                            <div class="flex flex-wrap gap-2 lg:justify-end">
                                <Button variant="outline" size="sm" as-child>
                                    <Link
                                        :href="edit(user.id)"
                                        :aria-label="`Edit ${user.name}`"
                                        >Edit</Link
                                    >
                                </Button>
                                <Dialog v-if="user.can_delete">
                                    <DialogTrigger as-child>
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            :class="quietDelete"
                                            :aria-label="`Delete ${user.name}`"
                                            >Delete</Button
                                        >
                                    </DialogTrigger>
                                    <DialogContent>
                                        <Form
                                            v-bind="
                                                UserController.destroy.form(
                                                    user.id,
                                                )
                                            "
                                            class="space-y-6"
                                            v-slot="{ processing }"
                                        >
                                            <DialogHeader class="space-y-3">
                                                <DialogTitle
                                                    >Delete
                                                    {{
                                                        user.name
                                                    }}?</DialogTitle
                                                >
                                                <DialogDescription>
                                                    {{ user.email }} won't be
                                                    able to log in any more.
                                                    This can't be undone.
                                                </DialogDescription>
                                            </DialogHeader>
                                            <DialogFooter class="gap-2">
                                                <DialogClose as-child>
                                                    <Button variant="secondary"
                                                        >Cancel</Button
                                                    >
                                                </DialogClose>
                                                <Button
                                                    type="submit"
                                                    variant="destructive"
                                                    :disabled="processing"
                                                    data-test="confirm-delete-user"
                                                    >Delete user</Button
                                                >
                                            </DialogFooter>
                                        </Form>
                                    </DialogContent>
                                </Dialog>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
