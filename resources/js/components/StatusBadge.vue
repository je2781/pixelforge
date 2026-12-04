<script setup lang="ts">
import type { GenerationStatus } from '@/types';
import { CheckCircle2, Clock, Loader2, Send, XCircle } from 'lucide-vue-next';
import { computed } from 'vue';

const props = defineProps<{ status: GenerationStatus }>();

const config = computed(
    () =>
        ({
            pending: { label: 'Submitting', icon: Send, spin: false, classes: 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200' },
            queued: { label: 'Queued', icon: Clock, spin: false, classes: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200' },
            processing: {
                label: 'Processing',
                icon: Loader2,
                spin: true,
                classes: 'bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-200',
            },
            succeeded: {
                label: 'Succeeded',
                icon: CheckCircle2,
                spin: false,
                classes: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200',
            },
            failed: { label: 'Failed', icon: XCircle, spin: false, classes: 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-200' },
        })[props.status],
);
</script>

<template>
    <span :class="['inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium', config.classes]">
        <component :is="config.icon" :class="['size-3.5', config.spin && 'animate-spin']" />
        {{ config.label }}
    </span>
</template>
