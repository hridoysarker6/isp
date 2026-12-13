<script setup lang="ts">
import BarChart, { type Chart } from '@/components/charts/BarChart.vue';
import Heatmap, { type Heat } from '@/components/charts/Heatmap.vue';
import RankBars, { type Breakdown } from '@/components/charts/RankBars.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { codeLabel } from '@/lib/labels';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';

interface Report {
    tiles: { label: string; value: number; kind: string }[];
    charts: Chart[];
    breakdowns: Breakdown[];
    heatmap?: Heat;
    table: { columns: { label: string; kind: string }[]; rows: (string | number)[][] };
}
const props = defineProps<{
    modules: string[];
    filters: { module: string; from: string; to: string; zone: number | null };
    zones: { id: number; name: string }[];
    report: Report | null;
    error: string | null;
}>();

const { t, n } = useI18n();
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Reports & graphs'), href: '/admin/analytics' }];
const names: Record<string, string> = {
    customers: 'Customers', billing: 'Billing', payments: 'Payments', tickets: 'Tickets',
    expenses: 'Expenses', payroll: 'Payroll', resellers: 'Resellers', collectors: 'Collectors',
    investments: 'Investments', technicians: 'Technicians',
};
// expenses and salary belong to the company, not to one zone
const zoned = computed(() => !['expenses', 'payroll'].includes(props.filters.module));

const form = reactive({ from: props.filters.from, to: props.filters.to, zone: props.filters.zone ?? 0 });
const query = (module: string) => ({ module, from: form.from, to: form.to, ...(form.zone ? { zone: form.zone } : {}) });
const open = (module: string) => router.get(route('admin.analytics'), query(module), { preserveScroll: true });
const csv = computed(() => route('admin.analytics.csv', query(props.filters.module)));

const money = (v: number) => `৳${n((v / 100).toLocaleString('en-IN', { maximumFractionDigits: 2 }))}`;
const cell = (value: string | number, kind: string) => {
    if (kind === 'money') return money(Number(value));
    if (kind === 'number') return n(value);
    if (kind === 'code') return t(codeLabel(String(value)));
    return String(value);
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Reports & graphs')" />
        <div class="space-y-4 p-4">
            <nav class="flex flex-wrap gap-2">
                <Button v-for="m in modules" :key="m" size="sm" :variant="m === filters.module ? 'default' : 'outline'" @click="open(m)">{{ t(names[m]) }}</Button>
            </nav>

            <form class="flex flex-wrap items-end gap-2" @submit.prevent="open(filters.module)">
                <label class="text-xs">{{ t('From') }}<Input v-model="form.from" type="date" class="w-40" /></label>
                <label class="text-xs">{{ t('To') }}<Input v-model="form.to" type="date" class="w-40" /></label>
                <label v-if="zoned" class="text-xs">{{ t('Zone') }}
                    <select v-model.number="form.zone" class="block h-9 rounded-md border bg-background px-2 text-sm">
                        <option :value="0">{{ t('All zones') }}</option>
                        <option v-for="z in zones" :key="z.id" :value="z.id">{{ z.name }}</option>
                    </select>
                </label>
                <Button size="sm">{{ t('Show') }}</Button>
                <a v-if="report" :href="csv" class="inline-flex h-9 items-center rounded-md border px-3 text-sm">{{ t('Download CSV') }}</a>
            </form>

            <p v-if="error" class="text-sm text-destructive">{{ t(error) }}</p>

            <template v-if="report">
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <Card v-for="tile in report.tiles" :key="tile.label">
                        <CardContent class="p-4">
                            <p class="text-xs text-muted-foreground">{{ t(tile.label) }}</p>
                            <p class="text-2xl font-semibold">{{ tile.kind === 'money' ? money(tile.value) : n(tile.value) }}</p>
                        </CardContent>
                    </Card>
                </div>

                <Card v-for="c in report.charts" :key="c.title"><CardContent class="p-4"><BarChart :chart="c" /></CardContent></Card>

                <Card v-if="report.heatmap"><CardContent class="p-4"><Heatmap :data="report.heatmap" /></CardContent></Card>

                <div v-if="report.breakdowns.length" class="grid gap-3 lg:grid-cols-3">
                    <Card v-for="b in report.breakdowns" :key="b.title"><CardContent class="p-4"><RankBars :data="b" /></CardContent></Card>
                </div>

                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Details') }}</CardTitle></CardHeader>
                    <CardContent>
                        <p v-if="!report.table.rows.length" class="text-sm text-muted-foreground">{{ t('Nothing in this period.') }}</p>
                        <div v-else class="max-h-[32rem] overflow-auto">
                            <table class="w-full text-sm">
                                <thead class="sticky top-0 bg-card text-left text-muted-foreground">
                                    <tr><th v-for="c in report.table.columns" :key="c.label" class="p-2 font-medium" :class="['money', 'number'].includes(c.kind) ? 'text-right' : ''">{{ t(c.label) }}</th></tr>
                                </thead>
                                <tbody>
                                    <tr v-for="(row, i) in report.table.rows" :key="i" class="border-t">
                                        <td v-for="(value, k) in row" :key="k" class="p-2" :class="['money', 'number'].includes(report.table.columns[k].kind) ? 'text-right tabular-nums' : ''">{{ cell(value, report.table.columns[k].kind) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <p v-if="report.table.rows.length >= 1000" class="pt-2 text-xs text-muted-foreground">{{ t('Only the first 1000 rows are listed; narrow the dates for the rest.') }}</p>
                    </CardContent>
                </Card>
            </template>
        </div>
    </AppLayout>
</template>
