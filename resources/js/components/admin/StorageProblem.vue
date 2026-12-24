<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { edit as worldStorage } from '@/routes/admin/world-storage';

// No server can start without world storage (#5288): say so before someone tries (#6749).
defineProps<{ problem: string | null }>();
</script>

<template>
    <p
        v-if="problem"
        class="text-sm text-destructive"
        data-test="storage-problem"
    >
        No server can start yet. {{ problem }}
        <Link :href="worldStorage()" class="underline">Open World storage</Link>
    </p>
</template>
