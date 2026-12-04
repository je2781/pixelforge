<script setup lang="ts">
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatUsd } from '@/lib/money';
import type { BreadcrumbItem, SharedData } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { CheckCircle2 } from 'lucide-vue-next';
import { computed } from 'vue';

interface Transaction {
    id: number;
    generation_id: number | null;
    type: 'purchase' | 'hold' | 'release' | 'charge';
    amount_nano: number;
    description: string;
    created_at: string;
}

defineProps<{
    packs: number[];
    transactions: {
        data: Transaction[];
        prev_page_url: string | null;
        next_page_url: string | null;
        current_page: number;
        last_page: number;
    };
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Credits', href: '/credits' }];

const page = usePage<SharedData>();
const balance = computed(() => page.props.auth.user.balance_nano);
const form = useForm({ amount: 0 });

function buy(amount: number) {
    form.amount = amount;
    form.post(route('credits.store'), { preserveScroll: true });
}
</script>

<template>
    <Head title="Credits" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto flex w-full max-w-4xl flex-col gap-6 p-4">
            <section class="rounded-xl border border-sidebar-border/70 bg-card p-6 dark:border-sidebar-border">
                <div class="text-sm text-muted-foreground">Your balance</div>
                <div class="text-4xl font-semibold tabular-nums" :title="formatUsd(balance)">{{ formatUsd(balance, 2) }}</div>
                <p class="mt-1 text-sm text-muted-foreground">
                    Credits are US dollars. Generations hold their maximum possible cost while they run, then only the exact cost is kept.
                </p>

                <div
                    v-if="page.props.flash.success"
                    class="mt-4 flex items-center gap-2 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200"
                >
                    <CheckCircle2 class="size-4" /> {{ page.props.flash.success }}
                </div>

                <div class="mt-5">
                    <div class="mb-2 text-sm font-medium">Buy credits</div>
                    <div class="flex flex-wrap gap-2">
                        <Button v-for="pack in packs" :key="pack" variant="outline" :disabled="form.processing" @click="buy(pack)"
                            >+ ${{ pack }}</Button
                        >
                    </div>
                    <p class="mt-2 text-xs text-muted-foreground">This is a demo: no payment is taken.</p>
                </div>
            </section>

            <section class="rounded-xl border border-sidebar-border/70 bg-card dark:border-sidebar-border">
                <h2 class="border-b px-4 py-3 font-semibold">Activity</h2>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-left text-xs text-muted-foreground">
                            <tr>
                                <th class="px-4 py-2 font-medium">When</th>
                                <th class="px-4 py-2 font-medium">What</th>
                                <th class="px-4 py-2 text-right font-medium">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="t in transactions.data" :key="t.id" class="border-t">
                                <td class="whitespace-nowrap px-4 py-2 text-muted-foreground">{{ new Date(t.created_at).toLocaleString() }}</td>
                                <td class="px-4 py-2">
                                    {{ t.description }}
                                    <span v-if="t.generation_id" class="text-muted-foreground">· generation #{{ t.generation_id }}</span>
                                </td>
                                <td
                                    :class="[
                                        'whitespace-nowrap px-4 py-2 text-right tabular-nums',
                                        t.amount_nano >= 0 ? 'text-emerald-700 dark:text-emerald-400' : '',
                                    ]"
                                >
                                    {{ t.amount_nano >= 0 ? '+' : '' }}{{ formatUsd(t.amount_nano) }}
                                </td>
                            </tr>
                            <tr v-if="transactions.data.length === 0">
                                <td colspan="3" class="px-4 py-8 text-center text-muted-foreground">No activity yet.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <nav v-if="transactions.last_page > 1" class="flex items-center justify-between border-t px-4 py-3 text-sm">
                    <Link v-if="transactions.prev_page_url" :href="transactions.prev_page_url" class="underline">Newer</Link>
                    <span v-else />
                    <span class="text-muted-foreground">Page {{ transactions.current_page }} of {{ transactions.last_page }}</span>
                    <Link v-if="transactions.next_page_url" :href="transactions.next_page_url" class="underline">Older</Link>
                    <span v-else />
                </nav>
            </section>
        </div>
    </AppLayout>
</template>
