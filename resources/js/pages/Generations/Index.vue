<script setup lang="ts">
import GenerationCard from '@/components/GenerationCard.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { estimateCost } from '@/lib/estimate';
import { formatUsd } from '@/lib/money';
import { cn } from '@/lib/utils';
import type { BreadcrumbItem, Generation, Paginated, Pricing, SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ImagePlus, Loader2, Plus, X } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';

const props = defineProps<{
    generations: Paginated<Generation>;
    pricing: Pricing | null;
    markupPercent: number;
    sizes: string[];
    qualities: string[];
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Generate', href: '/generations' }];

const SIZE_LABELS: Record<string, string> = { '1024x1024': 'Square', '1536x1024': 'Landscape', '1024x1536': 'Portrait' };
const MAX_PROMPT = 4000;
const MAX_REFERENCES = 4;

const page = usePage<SharedData>();
const balance = computed(() => page.props.auth.user.balance_nano);

const form = useForm({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [] as string[],
});

const estimate = computed(() =>
    props.pricing
        ? estimateCost(
              props.pricing,
              props.markupPercent,
              form.prompt,
              form.size,
              form.quality,
              form.reference_images.filter((url) => url.trim() !== '').length,
          )
        : null,
);

// Includes server-only keys such as "balance" and "reference_images.0".
const errors = computed(() => form.errors as Record<string, string | undefined>);

const canAfford = computed(() => !estimate.value || balance.value >= estimate.value.cost.high);

function submit() {
    form.transform((data) => ({ ...data, reference_images: data.reference_images.map((url) => url.trim()).filter(Boolean) })).post(
        route('generations.store'),
        {
            preserveScroll: true,
            onSuccess: () => form.reset('prompt', 'reference_images'),
        },
    );
}

// Live status: while anything is unfinished, reload just the list (and the balance) every few seconds.
const hasUnfinished = computed(() => props.generations.data.some((g) => g.status !== 'succeeded' && g.status !== 'failed'));
let timer: ReturnType<typeof setInterval> | undefined;

function startPolling() {
    stopPolling();
    timer = setInterval(() => router.reload({ only: ['generations', 'auth'] }), 3000);
}

function stopPolling() {
    clearInterval(timer);
    timer = undefined;
}

watch(hasUnfinished, (unfinished) => (unfinished ? startPolling() : stopPolling()));
onMounted(() => hasUnfinished.value && startPolling());
onBeforeUnmount(stopPolling);

const tokenRows = computed(() => {
    if (!estimate.value || !props.pricing) return [];
    const t = estimate.value.tokens;
    const range = (r: { low: number; high: number }) =>
        r.low === r.high ? r.low.toLocaleString() : `${r.low.toLocaleString()}–${r.high.toLocaleString()}`;

    return [
        {
            label: 'Prompt text',
            tokens: range(t.input_text_tokens),
            rate: props.pricing.rates.input_text_tokens,
            note: 'about 1 token per 4 characters, ±15%',
        },
        { label: 'Reference images', tokens: range(t.input_image_tokens), rate: props.pricing.rates.input_image_tokens, note: '765 per image' },
        { label: 'Image output', tokens: range(t.output_tokens), rate: props.pricing.rates.output_tokens, note: 'exact for size and quality' },
        { label: 'Reasoning', tokens: range(t.reasoning_tokens), rate: props.pricing.rates.reasoning_tokens, note: 'only known once finished' },
    ];
});
</script>

<template>
    <Head title="Generate" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="grid gap-6 p-4 lg:grid-cols-[minmax(0,26rem)_minmax(0,1fr)]">
            <!-- Form -->
            <section class="lg:sticky lg:top-4 lg:self-start">
                <form
                    class="flex flex-col gap-5 rounded-xl border border-sidebar-border/70 bg-card p-5 dark:border-sidebar-border"
                    @submit.prevent="submit"
                >
                    <div>
                        <h1 class="text-lg font-semibold">Generate an image</h1>
                        <p class="text-sm text-muted-foreground">Images are made by Pixelforge. You pay for what each one actually uses.</p>
                    </div>

                    <div class="grid gap-2">
                        <div class="flex items-baseline justify-between">
                            <Label for="prompt">Prompt</Label>
                            <span :class="['text-xs tabular-nums', form.prompt.length > MAX_PROMPT ? 'text-red-600' : 'text-muted-foreground']">
                                {{ [...form.prompt].length.toLocaleString() }} / {{ MAX_PROMPT.toLocaleString() }}
                            </span>
                        </div>
                        <textarea
                            id="prompt"
                            v-model="form.prompt"
                            rows="5"
                            required
                            :maxlength="MAX_PROMPT"
                            placeholder="A lighthouse on a cliff at dawn, oil painting"
                            class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm shadow-sm placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
                        />
                        <InputError :message="form.errors.prompt" />
                        <details class="text-xs text-muted-foreground">
                            <summary class="cursor-pointer select-none">Test keywords</summary>
                            <p class="mt-1">
                                Add <code>[fail]</code>, <code>[slow]</code>, <code>[duplicate]</code>, <code>[succeed]</code>,
                                <code>[blocked]</code> or <code>[overloaded]</code> to a prompt to make Pixelforge behave that way.
                            </p>
                        </details>
                    </div>

                    <div class="grid gap-2">
                        <Label>Size</Label>
                        <div class="grid grid-cols-3 gap-2">
                            <button
                                v-for="size in sizes"
                                :key="size"
                                type="button"
                                :class="
                                    cn(
                                        'rounded-md border px-2 py-2 text-left text-sm transition-colors',
                                        form.size === size ? 'border-primary bg-primary/5 ring-1 ring-primary' : 'hover:bg-accent',
                                    )
                                "
                                @click="form.size = size"
                            >
                                <div class="font-medium">{{ SIZE_LABELS[size] }}</div>
                                <div class="text-xs text-muted-foreground">{{ size.replace('x', '×') }}</div>
                            </button>
                        </div>
                        <InputError :message="form.errors.size" />
                    </div>

                    <div class="grid gap-2">
                        <Label>Quality</Label>
                        <div class="grid grid-cols-3 gap-2">
                            <button
                                v-for="quality in qualities"
                                :key="quality"
                                type="button"
                                :class="
                                    cn(
                                        'rounded-md border px-2 py-2 text-sm capitalize transition-colors',
                                        form.quality === quality ? 'border-primary bg-primary/5 ring-1 ring-primary' : 'hover:bg-accent',
                                    )
                                "
                                @click="form.quality = quality"
                            >
                                {{ quality }}
                            </button>
                        </div>
                        <InputError :message="form.errors.quality" />
                    </div>

                    <div class="grid gap-2">
                        <div class="flex items-baseline justify-between">
                            <Label>Reference images <span class="font-normal text-muted-foreground">(optional)</span></Label>
                            <span class="text-xs text-muted-foreground">{{ form.reference_images.length }} / {{ MAX_REFERENCES }}</span>
                        </div>
                        <div v-for="(_, index) in form.reference_images" :key="index" class="grid gap-1">
                            <div class="flex gap-2">
                                <Input v-model="form.reference_images[index]" type="url" placeholder="https://example.com/style.png" />
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    aria-label="Remove reference image"
                                    @click="form.reference_images.splice(index, 1)"
                                >
                                    <X class="size-4" />
                                </Button>
                            </div>
                            <InputError :message="errors[`reference_images.${index}`]" />
                        </div>
                        <Button
                            v-if="form.reference_images.length < MAX_REFERENCES"
                            type="button"
                            variant="outline"
                            size="sm"
                            class="justify-self-start"
                            @click="form.reference_images.push('')"
                        >
                            <Plus class="size-4" /> Add reference image URL
                        </Button>
                        <InputError :message="form.errors.reference_images" />
                    </div>

                    <!-- Cost -->
                    <div class="rounded-lg border bg-muted/40 p-4 text-sm">
                        <template v-if="estimate">
                            <div class="flex items-baseline justify-between">
                                <span class="font-medium">Estimated cost</span>
                                <span class="text-lg font-semibold tabular-nums">≈ {{ formatUsd(estimate.cost.expected, 4) }}</span>
                            </div>
                            <p class="text-xs text-muted-foreground">
                                Between {{ formatUsd(estimate.cost.low, 4) }} and {{ formatUsd(estimate.cost.high, 4) }}, depending on how much the
                                model reasons. You're charged the exact amount once it finishes. Failed generations are free.
                            </p>

                            <details class="mt-2 text-xs">
                                <summary class="cursor-pointer select-none text-muted-foreground">How this is worked out</summary>
                                <table class="mt-2 w-full">
                                    <tbody>
                                        <tr v-for="row in tokenRows" :key="row.label" class="align-top">
                                            <td class="py-0.5 pr-2">
                                                {{ row.label }}
                                                <div class="text-muted-foreground">{{ row.note }}</div>
                                            </td>
                                            <td class="py-0.5 pr-2 text-right tabular-nums">{{ row.tokens }}</td>
                                            <td class="py-0.5 text-right tabular-nums text-muted-foreground">${{ row.rate }}/1M</td>
                                        </tr>
                                    </tbody>
                                </table>
                                <p class="mt-2 text-muted-foreground">Pixelforge's token prices plus our {{ markupPercent }}% service fee.</p>
                            </details>

                            <div class="mt-3 flex items-baseline justify-between border-t pt-3">
                                <span class="text-muted-foreground">Your balance</span>
                                <span class="tabular-nums">{{ formatUsd(balance, 2) }}</span>
                            </div>
                            <p class="text-xs text-muted-foreground">
                                We hold up to {{ formatUsd(estimate.cost.high, 4) }} until it finishes, then return the difference.
                            </p>

                            <div
                                v-if="!canAfford"
                                class="mt-3 rounded-md border border-amber-300 bg-amber-50 p-3 text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100"
                            >
                                You need at least {{ formatUsd(estimate.cost.high, 4) }} available for this generation.
                                <Link :href="route('credits.index')" class="font-medium underline">Buy credits</Link>
                            </div>
                        </template>
                        <p v-else class="text-amber-700 dark:text-amber-300">
                            We couldn't load Pixelforge's prices just now, so we can't show an estimate. Please refresh in a moment.
                        </p>
                        <InputError class="mt-2" :message="errors.balance" />
                    </div>

                    <Button type="submit" size="lg" :disabled="form.processing || !estimate || !canAfford || form.prompt.trim() === ''">
                        <Loader2 v-if="form.processing" class="size-4 animate-spin" />
                        <ImagePlus v-else class="size-4" />
                        Generate<template v-if="estimate"> · ≈ {{ formatUsd(estimate.cost.expected, 4) }}</template>
                    </Button>
                </form>
            </section>

            <!-- History -->
            <section class="flex flex-col gap-4">
                <div class="flex items-baseline justify-between">
                    <h2 class="text-lg font-semibold">Your generations</h2>
                    <span class="text-sm text-muted-foreground">{{ generations.meta.total }} total</span>
                </div>

                <div v-if="generations.data.length === 0" class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground">
                    Nothing here yet. Write a prompt to make your first image.
                </div>

                <div v-else class="grid gap-4 sm:grid-cols-2 2xl:grid-cols-3">
                    <GenerationCard v-for="generation in generations.data" :key="generation.id" :generation="generation" />
                </div>

                <nav v-if="generations.meta.last_page > 1" class="flex items-center justify-between text-sm">
                    <Link v-if="generations.links.prev" :href="generations.links.prev" preserve-scroll class="underline">Newer</Link>
                    <span v-else />
                    <span class="text-muted-foreground">Page {{ generations.meta.current_page }} of {{ generations.meta.last_page }}</span>
                    <Link v-if="generations.links.next" :href="generations.links.next" preserve-scroll class="underline">Older</Link>
                    <span v-else />
                </nav>
            </section>
        </div>
    </AppLayout>
</template>
