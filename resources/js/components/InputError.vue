<script setup lang="ts">
import { onMounted, useId, useTemplateRef, watch } from 'vue';
import { linkError } from '@/lib/fieldErrors';

const props = defineProps<{
    message?: string;
}>();

const id = `error-${useId()}`;
const root = useTemplateRef('root');

const link = () => {
    if (root.value) {
        linkError(root.value, id, props.message);
    }
};

onMounted(link);
watch(() => props.message, link, { flush: 'post' });
</script>

<template>
    <div v-show="message" ref="root">
        <!-- v-if: a screen reader announces an alert when it appears. -->
        <p
            v-if="message"
            :id="id"
            role="alert"
            class="text-sm text-red-600 dark:text-red-500"
        >
            {{ message }}
        </p>
    </div>
</template>
