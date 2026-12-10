<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import StepUpCard from '@/components/StepUpCard.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Check { source: number; ours: number; ok: boolean }
interface Report {
    has_data: boolean; batches: number; balance_customers: number; checks: Record<string, Check>; by_package: { package: string; source: number; ours: number; ok: boolean }[];
    active: number; lists: Record<string, number>; differ_percent: number; tolerance_percent: number; billing_ok: boolean; counts_ok: boolean;
}
interface Item { key: string; ok: boolean; level: string; detail: string }
interface Readiness { state: string; items: Item[]; can_run: boolean; done: Record<string, string | number> | null }
interface Row { code: string; name: string; phone: string; package: string; price_minor: number; balance_minor: number }
const props = defineProps<{ report: Report; readiness: Readiness; list: { kind: string; rows: Row[] } | null; today: string }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Go-live'), href: '/admin/cutover' }];
const money = (minor: number) => '৳' + n(minor / 100);
const taka = (k: string, v: number) => (k.endsWith('_minor') ? money(v) : n(v));

const form = useForm({ cutoff_date: props.today, due_in_days: 7, confirm_customers: '' as number | '' });
const run = () => {
    if (confirm(t('Make the old balances real and go live? This switches on SMS and billing for every customer.'))) form.post(route('admin.cutover.execute'), { preserveScroll: true });
};
const undo = useForm({ reason: '' });
const rollback = () => {
    if (confirm(t('Undo the cut-over and go back to shadow mode?'))) undo.post(route('admin.cutover.rollback'), { preserveScroll: true });
};
const show = (kind: string) => router.get(route('admin.cutover'), { list: kind }, { preserveScroll: true, preserveState: true });
const kinds = ['disabled_without_dues', 'active_with_big_dues', 'left_with_dues'];
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Go-live')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.migration || errors.user" />
            <StepUpCard />

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Does our data match the old software?') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <p v-if="!report.has_data" class="text-muted-foreground">{{ t('Import your customers first (Import customers page).') }}</p>
                    <template v-else>
                        <table class="w-full">
                            <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Measure') }}</th><th>{{ t('Old software') }}</th><th>{{ t('Here') }}</th><th /></tr></thead>
                            <tbody>
                                <tr v-for="(c, k) in report.checks" :key="k" class="border-t">
                                    <td class="py-1">{{ t(String(k)) }}</td><td>{{ taka(String(k), c.source) }}</td><td>{{ taka(String(k), c.ours) }}</td>
                                    <td><Badge :variant="c.ok ? 'secondary' : 'destructive'">{{ c.ok ? '✓' : '✗' }}</Badge></td>
                                </tr>
                                <tr v-for="p in report.by_package" :key="p.package" class="border-t">
                                    <td class="py-1">{{ t('Package') }}: {{ p.package }}</td><td>{{ n(p.source) }}</td><td>{{ n(p.ours) }}</td>
                                    <td><Badge :variant="p.ok ? 'secondary' : 'destructive'">{{ p.ok ? '✓' : '✗' }}</Badge></td>
                                </tr>
                            </tbody>
                        </table>
                    </template>
                </CardContent>
            </Card>

            <Card v-if="report.has_data">
                <CardHeader><CardTitle class="text-base">{{ t('Where our rules would treat people differently') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <p>{{ n(report.differ_percent) }}% {{ t('of customers differ') }} ({{ t('agreed limit') }} {{ n(report.tolerance_percent) }}%) <Badge :variant="report.billing_ok ? 'secondary' : 'destructive'">{{ report.billing_ok ? '✓' : '✗' }}</Badge></p>
                    <div v-for="k in kinds" :key="k" class="flex flex-wrap items-center justify-between gap-2 border-t pt-2">
                        <span>{{ t(k) }}: <strong>{{ n(report.lists[k] ?? 0) }}</strong></span>
                        <span class="flex gap-2">
                            <Button size="sm" variant="outline" @click="show(k)">{{ t('Show') }}</Button>
                            <a :href="route('admin.cutover.csv', { kind: k })" class="self-center text-xs underline">CSV</a>
                        </span>
                    </div>
                    <div v-if="list" class="overflow-x-auto rounded-md border">
                        <table class="w-full text-xs">
                            <thead class="text-left text-muted-foreground"><tr><th class="p-2">ID</th><th>{{ t('Name') }}</th><th>{{ t('Phone') }}</th><th>{{ t('Package') }}</th><th>{{ t('Balance') }}</th></tr></thead>
                            <tbody>
                                <tr v-for="r in list.rows" :key="r.code" class="border-t"><td class="p-2 font-mono">{{ r.code }}</td><td>{{ r.name }}</td><td>{{ r.phone }}</td><td>{{ r.package }}</td><td>{{ money(r.balance_minor) }}</td></tr>
                                <tr v-if="!list.rows.length"><td class="p-2 text-muted-foreground" colspan="5">{{ t('Nobody on this list.') }}</td></tr>
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Ready to go live?') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <div v-for="i in readiness.items" :key="i.key" class="flex items-center justify-between gap-2 border-b pb-1 last:border-0">
                        <span>{{ t(i.key) }} <span v-if="i.detail" class="text-xs text-muted-foreground">({{ i.detail }})</span></span>
                        <Badge :variant="i.ok ? 'secondary' : i.level === 'block' ? 'destructive' : 'outline'">{{ i.ok ? '✓' : i.level === 'block' ? t('Must fix') : t('Check') }}</Badge>
                    </div>

                    <form v-if="readiness.state === 'before'" class="grid gap-2 pt-2 md:grid-cols-4" @submit.prevent="run">
                        <label class="grid gap-1 text-xs">{{ t('Cut-off date') }}<Input v-model="form.cutoff_date" type="date" /></label>
                        <label class="grid gap-1 text-xs">{{ t('Days to pay old dues') }}<Input v-model="form.due_in_days" type="number" min="0" max="60" /></label>
                        <label class="grid gap-1 text-xs">{{ t('Type the number of customers with a balance') }} ({{ n(report.balance_customers) }})<Input v-model="form.confirm_customers" type="number" min="0" /></label>
                        <div class="flex items-end"><Button :disabled="!readiness.can_run || form.processing" variant="destructive">{{ t('Go live') }}</Button></div>
                        <InputError class="md:col-span-4" :message="form.errors.cutoff_date || form.errors.due_in_days || form.errors.confirm_customers" />
                    </form>

                    <div v-else-if="readiness.state === 'done' && readiness.done" class="space-y-2 pt-2">
                        <p class="rounded-md border p-3">{{ t('Live since the cut-off of') }} {{ readiness.done.cutoff_date }}: {{ n(Number(readiness.done.due_customers)) }} {{ t('customers owe') }} {{ money(Number(readiness.done.due_minor)) }}, {{ n(Number(readiness.done.advance_customers)) }} {{ t('have advance') }} {{ money(Number(readiness.done.advance_minor)) }}.</p>
                        <form class="flex gap-2" @submit.prevent="rollback"><Input v-model="undo.reason" :placeholder="t('Why are you going back?')" /><Button variant="outline" :disabled="undo.processing">{{ t('Undo the cut-over') }}</Button></form>
                        <InputError :message="undo.errors.reason" />
                    </div>
                    <p v-else-if="readiness.state === 'rolled_back'" class="rounded-md border p-3">{{ t('The cut-over was undone. Ask for help before trying again.') }}</p>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
