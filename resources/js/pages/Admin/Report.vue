<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatUsd } from '@/lib/money';
import type { BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { CheckCircle2, TriangleAlert } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Money {
    generations: number;
    provider_nano: number;
    charged_nano: number;
    profit_nano: number;
}

interface ReportUser {
    id: number;
    name: string;
    email: string;
}

const props = defineProps<{
    from: string;
    to: string;
    days: (Money & { date: string; pixelforge_nano: number | null; pixelforge_generations: number | null })[];
    users: (Money & { user: ReportUser })[];
    breakdown: (Money & { date: string; user: ReportUser })[];
    totals: Money & { pixelforge_nano: number | null };
    usageError: string | null;
}>();

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Admin report', href: '/admin/report' }];

const from = ref(props.from);
const to = ref(props.to);
const hideEmptyDays = ref(true);

const visibleDays = computed(() => (hideEmptyDays.value ? props.days.filter((d) => d.generations > 0 || (d.pixelforge_nano ?? 0) > 0) : props.days));
const totalsMatch = computed(() => props.totals.pixelforge_nano === null || props.totals.pixelforge_nano === props.totals.provider_nano);

function apply() {
    router.get(route('admin.report'), { from: from.value, to: to.value }, { preserveState: true });
}
</script>

<template>
    <Head title="Admin report" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-col gap-6 p-4">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 class="text-lg font-semibold">Spend, cost and profit</h1>
                    <p class="text-sm text-muted-foreground">
                        By UTC day of completion, which is how Pixelforge bills. Provider cost is checked against Pixelforge's
                        <code>GET /v1/usage</code>.
                    </p>
                </div>
                <form class="flex items-end gap-2" @submit.prevent="apply">
                    <div class="grid gap-1">
                        <Label for="from" class="text-xs">From</Label>
                        <Input id="from" v-model="from" type="date" />
                    </div>
                    <div class="grid gap-1">
                        <Label for="to" class="text-xs">To</Label>
                        <Input id="to" v-model="to" type="date" />
                    </div>
                    <Button type="submit">Apply</Button>
                </form>
            </div>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-xl border bg-card p-4">
                    <div class="text-sm text-muted-foreground">Credit spend (charged to users)</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ formatUsd(totals.charged_nano) }}</div>
                    <div class="text-xs text-muted-foreground">{{ totals.generations }} billed generations</div>
                </div>
                <div class="rounded-xl border bg-card p-4">
                    <div class="text-sm text-muted-foreground">Provider cost (our records)</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ formatUsd(totals.provider_nano) }}</div>
                </div>
                <div class="rounded-xl border bg-card p-4">
                    <div class="text-sm text-muted-foreground">Profit</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ formatUsd(totals.profit_nano) }}</div>
                </div>
                <div :class="['rounded-xl border p-4', totalsMatch ? 'bg-card' : 'border-red-300 bg-red-50 dark:border-red-900 dark:bg-red-950/40']">
                    <div class="text-sm text-muted-foreground">Pixelforge reports</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ formatUsd(totals.pixelforge_nano) }}</div>
                    <div v-if="totals.pixelforge_nano !== null" class="flex items-center gap-1 text-xs">
                        <template v-if="totalsMatch"><CheckCircle2 class="size-3.5 text-emerald-600" /> Matches our records exactly</template>
                        <template v-else
                            ><TriangleAlert class="size-3.5 text-red-600" /> Off by
                            {{ formatUsd(totals.pixelforge_nano - totals.provider_nano) }}</template
                        >
                    </div>
                </div>
            </div>

            <p v-if="usageError" class="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-100">
                {{ usageError }}
            </p>

            <section class="rounded-xl border bg-card">
                <div class="flex items-center justify-between border-b px-4 py-3">
                    <h2 class="font-semibold">By day</h2>
                    <label class="flex items-center gap-2 text-sm text-muted-foreground">
                        <input v-model="hideEmptyDays" type="checkbox" class="rounded" /> Hide days without usage
                    </label>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-right text-xs text-muted-foreground">
                            <tr>
                                <th class="px-4 py-2 text-left font-medium">Date (UTC)</th>
                                <th class="px-4 py-2 font-medium">Generations</th>
                                <th class="px-4 py-2 font-medium">Credit spend</th>
                                <th class="px-4 py-2 font-medium">Provider cost</th>
                                <th class="px-4 py-2 font-medium">Profit</th>
                                <th class="px-4 py-2 font-medium">Pixelforge /v1/usage</th>
                                <th class="px-4 py-2 font-medium">Difference</th>
                            </tr>
                        </thead>
                        <tbody class="text-right tabular-nums">
                            <tr v-for="d in visibleDays" :key="d.date" class="border-t">
                                <td class="px-4 py-2 text-left">{{ d.date }}</td>
                                <td class="px-4 py-2">
                                    {{ d.generations }}
                                    <span v-if="d.pixelforge_generations !== null && d.pixelforge_generations !== d.generations" class="text-red-600"
                                        >({{ d.pixelforge_generations }})</span
                                    >
                                </td>
                                <td class="px-4 py-2">{{ formatUsd(d.charged_nano) }}</td>
                                <td class="px-4 py-2">{{ formatUsd(d.provider_nano) }}</td>
                                <td class="px-4 py-2">{{ formatUsd(d.profit_nano) }}</td>
                                <td class="px-4 py-2">{{ formatUsd(d.pixelforge_nano) }}</td>
                                <td class="px-4 py-2">
                                    <template v-if="d.pixelforge_nano === null">—</template>
                                    <span v-else-if="d.pixelforge_nano === d.provider_nano" class="text-emerald-600">✓</span>
                                    <span v-else class="font-medium text-red-600">{{ formatUsd(d.pixelforge_nano - d.provider_nano) }}</span>
                                </td>
                            </tr>
                            <tr v-if="visibleDays.length === 0">
                                <td colspan="7" class="px-4 py-8 text-center text-muted-foreground">No usage in this range.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <div class="grid gap-6 xl:grid-cols-2">
                <section class="rounded-xl border bg-card">
                    <h2 class="border-b px-4 py-3 font-semibold">By user</h2>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="text-right text-xs text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-2 text-left font-medium">User</th>
                                    <th class="px-4 py-2 font-medium">Generations</th>
                                    <th class="px-4 py-2 font-medium">Credit spend</th>
                                    <th class="px-4 py-2 font-medium">Provider cost</th>
                                    <th class="px-4 py-2 font-medium">Profit</th>
                                </tr>
                            </thead>
                            <tbody class="text-right tabular-nums">
                                <tr v-for="u in users" :key="u.user.id" class="border-t">
                                    <td class="px-4 py-2 text-left">
                                        {{ u.user.name }}
                                        <div class="text-xs text-muted-foreground">{{ u.user.email }}</div>
                                    </td>
                                    <td class="px-4 py-2">{{ u.generations }}</td>
                                    <td class="px-4 py-2">{{ formatUsd(u.charged_nano) }}</td>
                                    <td class="px-4 py-2">{{ formatUsd(u.provider_nano) }}</td>
                                    <td class="px-4 py-2">{{ formatUsd(u.profit_nano) }}</td>
                                </tr>
                                <tr v-if="users.length === 0">
                                    <td colspan="5" class="px-4 py-8 text-center text-muted-foreground">No usage in this range.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="rounded-xl border bg-card">
                    <h2 class="border-b px-4 py-3 font-semibold">By day and user</h2>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="text-right text-xs text-muted-foreground">
                                <tr>
                                    <th class="px-4 py-2 text-left font-medium">Date</th>
                                    <th class="px-4 py-2 text-left font-medium">User</th>
                                    <th class="px-4 py-2 font-medium">Gens</th>
                                    <th class="px-4 py-2 font-medium">Spend</th>
                                    <th class="px-4 py-2 font-medium">Cost</th>
                                    <th class="px-4 py-2 font-medium">Profit</th>
                                </tr>
                            </thead>
                            <tbody class="text-right tabular-nums">
                                <tr v-for="row in breakdown" :key="`${row.date}-${row.user.id}`" class="border-t">
                                    <td class="whitespace-nowrap px-4 py-2 text-left">{{ row.date }}</td>
                                    <td class="px-4 py-2 text-left">{{ row.user.email }}</td>
                                    <td class="px-4 py-2">{{ row.generations }}</td>
                                    <td class="px-4 py-2">{{ formatUsd(row.charged_nano) }}</td>
                                    <td class="px-4 py-2">{{ formatUsd(row.provider_nano) }}</td>
                                    <td class="px-4 py-2">{{ formatUsd(row.profit_nano) }}</td>
                                </tr>
                                <tr v-if="breakdown.length === 0">
                                    <td colspan="6" class="px-4 py-8 text-center text-muted-foreground">No usage in this range.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </div>
    </AppLayout>
</template>
