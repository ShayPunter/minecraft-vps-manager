<script setup lang="ts">
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { leaving } from '@/composables/useLeaveGuard';

// The question useLeaveGuard asks (#6736). One on every page that has something to lose.

function leave(): void {
    const question = leaving.value;
    leaving.value = null;
    question?.leave();
}
</script>

<template>
    <Dialog
        :open="leaving !== null"
        @update:open="(open) => !open && (leaving = null)"
    >
        <DialogContent data-test="leave-dialog">
            <DialogHeader>
                <DialogTitle>Leave this page?</DialogTitle>
                <DialogDescription as="div" class="space-y-1 break-words">
                    <p v-for="lost in leaving?.lost" :key="lost">{{ lost }}</p>
                </DialogDescription>
            </DialogHeader>
            <DialogFooter>
                <Button type="button" variant="outline" @click="leaving = null"
                    >Stay</Button
                >
                <Button type="button" variant="destructive" @click="leave"
                    >Leave</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
