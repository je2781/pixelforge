<script setup lang="ts">
import StatusBadge from '@/components/StatusBadge.vue';
import { formatUsd } from '@/lib/money';
import type { Generation } from '@/types';
import { router } from '@inertiajs/vue3';
import { AlertTriangle, ImageOff, RefreshCw } from 'lucide-vue-next';
import { computed } from 'vue';

const props = defineProps<{ generation: Generation }>();

const WAITING_REASONS: Record<string, string> = {
    rate_limit_exceeded: 'Pixelforge rate limit reached, retrying shortly',
    concurrency_limit_exceeded: 'Waiting for another generation to finish',
    overloaded: 'Pixelforge is overloaded, retrying',
    network_error: 'Could not reach Pixelforge, retrying',
};

const g = computed(() => props.generation);
const inFlight = computed(() => g.value.status === 'queued' || g.value.status === 'processing');
const aspect = computed(
    () => ({ '1024x1024': 'aspect-square', '1536x1024': 'aspect-[3/2]', '1024x1536': 'aspect-[2/3]' })[g.value.size] ?? 'aspect-square',
);

const statusLine = computed(() => {
    switch (g.value.status) {
        case 'pending':
            return g.value.waiting_reason ? (WAITING_REASONS[g.value.waiting_reason] ?? 'Retrying submission') : 'Sending to Pixelforge…';
        case 'queued':
            return "Waiting in Pixelforge's queue…";
        case 'processing':
            return 'Generating… usually 5–30 seconds';
        default:
            return null;
    }
});

function checkNow() {
    router.post(route('generations.refresh', { generation: g.value.id }), {}, { preserveScroll: true, only: ['generations', 'auth'] });
}

function formatTime(value: string | null) {
    return value ? new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '';
}
</script>

<template>
    <article class="flex flex-col overflow-hidden rounded-xl border border-sidebar-border/70 bg-card dark:border-sidebar-border">
        <div :class="['relative w-full bg-muted', aspect]">
            <a v-if="g.image_url" :href="g.image_url" target="_blank" rel="noopener">
                <img :src="g.image_url" :alt="g.prompt" class="absolute inset-0 size-full object-cover" loading="lazy" />
            </a>

            <div
                v-else-if="g.status === 'succeeded'"
                class="absolute inset-0 flex flex-col items-center justify-center gap-2 p-4 text-center text-sm text-muted-foreground"
            >
                <ImageOff class="size-6" />
                {{ g.image_expired ? "Pixelforge's image link expired 24 hours after it finished." : 'Image unavailable.' }}
            </div>

            <div
                v-else-if="g.status === 'failed'"
                class="absolute inset-0 flex flex-col items-center justify-center gap-2 bg-red-50 p-4 text-center text-sm text-red-800 dark:bg-red-950/40 dark:text-red-200"
            >
                <AlertTriangle class="size-6" />
                <p>{{ g.error_message }}</p>
                <code v-if="g.error_code" class="text-xs opacity-70">{{ g.error_code }}</code>
            </div>

            <div
                v-else
                class="absolute inset-0 flex animate-pulse flex-col items-center justify-center gap-2 p-4 text-center text-sm text-muted-foreground"
            >
                <p>{{ statusLine }}</p>
            </div>
        </div>

        <div class="flex flex-1 flex-col gap-2 p-3 text-sm">
            <div class="flex items-center justify-between gap-2">
                <StatusBadge :status="g.status" />
                <span class="text-xs text-muted-foreground">{{ formatTime(g.created_at) }}</span>
            </div>

            <p class="line-clamp-2" :title="g.prompt">{{ g.prompt }}</p>
            <p class="text-xs text-muted-foreground">
                {{ g.size.replace('x', '×') }} · {{ g.quality }} quality
                <template v-if="g.reference_images.length">
                    · {{ g.reference_images.length }} reference image{{ g.reference_images.length > 1 ? 's' : '' }}</template
                >
            </p>

            <dl class="mt-auto grid grid-cols-2 gap-x-3 gap-y-1 border-t pt-2 text-xs">
                <dt class="text-muted-foreground">Estimated</dt>
                <dd class="text-right tabular-nums">≈ {{ formatUsd(g.estimated_cost_nano, 4) }}</dd>

                <dt class="text-muted-foreground">Actual cost</dt>
                <dd class="text-right font-medium tabular-nums">
                    <template v-if="g.status === 'succeeded'">
                        <span :title="g.usage ? `${g.usage.total_tokens.toLocaleString()} tokens` : ''">{{ formatUsd(g.charged_nano) }}</span>
                    </template>
                    <template v-else-if="g.status === 'failed'">$0.00 <span class="font-normal text-muted-foreground">(not charged)</span></template>
                    <template v-else><span class="font-normal text-muted-foreground">when finished</span></template>
                </dd>
            </dl>

            <button
                v-if="inFlight"
                type="button"
                class="inline-flex items-center gap-1 self-start text-xs text-muted-foreground hover:text-foreground"
                @click="checkNow"
            >
                <RefreshCw class="size-3" /> Check with Pixelforge now
            </button>
        </div>
    </article>
</template>
