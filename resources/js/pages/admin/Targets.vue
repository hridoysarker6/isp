<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { codeLabel } from '@/lib/labels';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Target { branch: string | null; branch_id: number; metric: string; target: number; actual: number; percent: number; expected: number; projected: number; status: string; days_left: number }
interface HistoryMonth { period: string; rows: { metric: string; target: number; actual: number; percent: number; status: string }[] }
interface Plan { id: number; code: string; name: string; type: string; value: number; months: number | null; needs_approval: boolean; is_active: boolean }
const props = defineProps<{ period: string; targets: Target[]; history: HistoryMonth[]; plans: Plan[]; branches: { id: number; name: string }[]; metrics: string[] }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Targets & discounts'), href: '/admin/targets' }];
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';

const month = ref(props.period);
const go = () => router.get(route('admin.targets'), { period: month.value }, { preserveState: true });
const target = useForm({ period: props.period, branch_id: 0, metric: 'new_customers', value: 0 });
const saveTarget = () => { target.period = month.value; target.put(route('admin.targets.set'), { preserveScroll: true }); };
const plan = useForm({ code: '', name: '', type: 'percent', value: 5, months: '' as number | '', needs_approval: false });
const savePlan = () => plan.post(route('admin.discount-plans.store'), { preserveScroll: true, onSuccess: () => plan.reset('code', 'name') });
const toggle = (p: Plan) => router.patch(route('admin.discount-plans.status', { plan: p.id }), { active: !p.is_active }, { preserveScroll: true });
const money = (m: string, v: number) => (m === 'collection_minor' ? `৳${n(Math.trunc(v / 100))}` : n(v));
const tone = (s: string) => ({ achieved: 'default', on_track: 'secondary', behind: 'destructive', missed: 'destructive', upcoming: 'outline' })[s] as 'default' | 'secondary' | 'destructive' | 'outline';
const bar = (s: string) => (s === 'behind' || s === 'missed' ? 'bg-destructive' : s === 'achieved' ? 'bg-green-600' : 'bg-primary');
const val = (p: Plan) => (p.type === 'percent' ? `${n(p.value)}%` : `৳${n(Math.trunc(p.value / 100))}`);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Targets')" />
        <div class="space-y-6 p-4">
            <InputError :message="errors.user" />
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Monthly targets') }}</CardTitle></CardHeader>
                <CardContent class="space-y-4">
                    <div class="flex items-center gap-2"><Input v-model="month" class="w-36" placeholder="2026-12" /><Button size="sm" variant="outline" @click="go">{{ t('Show') }}</Button></div>
                    <p v-if="!targets.length" class="text-sm text-muted-foreground">{{ t('No target set for this month.') }}</p>
                    <div v-for="x in targets" :key="x.branch_id + x.metric" class="space-y-1 text-sm">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span>{{ x.branch ?? t('Whole ISP') }} — {{ t(codeLabel(x.metric)) }}</span>
                            <span class="flex items-center gap-2"><Badge :variant="tone(x.status)">{{ t(codeLabel(x.status)) }}</Badge>{{ money(x.metric, x.actual) }} / {{ money(x.metric, x.target) }} ({{ n(x.percent) }}%)</span>
                        </div>
                        <div class="h-2 rounded bg-muted"><div class="h-2 rounded" :class="bar(x.status)" :style="{ width: x.percent + '%' }" /></div>
                        <p class="text-xs text-muted-foreground">{{ t('Expected by today') }}: {{ money(x.metric, x.expected) }} · {{ t('Month-end estimate') }}: {{ money(x.metric, x.projected) }} · {{ n(x.days_left) }} {{ t('days left') }}</p>
                    </div>
                    <form class="flex flex-wrap items-end gap-2 border-t pt-4" @submit.prevent="saveTarget">
                        <select v-model="target.branch_id" :class="sel"><option :value="0">{{ t('Whole ISP') }}</option><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></select>
                        <select v-model="target.metric" :class="sel"><option v-for="m in metrics" :key="m" :value="m">{{ t(codeLabel(m)) }}</option></select>
                        <Input v-model.number="target.value" class="w-32" type="number" min="0" />
                        <Button size="sm" :disabled="target.processing">{{ t('Save target') }}</Button>
                    </form>
                    <p class="text-xs text-muted-foreground">{{ t('Collection amounts are in poisha. Collection counts completed payments of the month minus refunds.') }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Last 6 months (whole ISP)') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <div v-for="h in history" :key="h.period" class="flex flex-wrap items-center gap-x-4 gap-y-1 border-b pb-2 last:border-0">
                        <span class="w-20 font-mono">{{ h.period }}</span>
                        <span v-if="!h.rows.length" class="text-muted-foreground">{{ t('No target set for this month.') }}</span>
                        <span v-for="r in h.rows" :key="r.metric" class="flex items-center gap-1">{{ t(codeLabel(r.metric)) }}: {{ money(r.metric, r.actual) }} / {{ money(r.metric, r.target) }}<Badge :variant="tone(r.status)">{{ t(codeLabel(r.status)) }}</Badge></span>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Discount plans') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <div v-for="p in plans" :key="p.id" class="flex flex-wrap items-center gap-2 text-sm">
                        <span class="font-mono">{{ p.code }}</span><span>{{ p.name }}</span><Badge variant="secondary">{{ val(p) }}</Badge>
                        <Badge v-if="p.months" variant="outline">{{ p.months }} {{ t('months') }}</Badge><Badge v-if="p.needs_approval" variant="outline">{{ t('needs approval') }}</Badge>
                        <Button size="sm" variant="ghost" class="ml-auto" @click="toggle(p)">{{ p.is_active ? t('Disable') : t('Enable') }}</Button>
                    </div>
                    <form class="flex flex-wrap items-end gap-2 border-t pt-4" @submit.prevent="savePlan">
                        <Input v-model="plan.code" class="w-28" placeholder="CODE" /><Input v-model="plan.name" class="w-52" :placeholder="t('Name')" />
                        <select v-model="plan.type" :class="sel"><option value="percent">%</option><option value="fixed">{{ t('Taka (poisha)') }}</option></select>
                        <Input v-model.number="plan.value" class="w-28" type="number" min="1" /><Input v-model.number="plan.months" class="w-28" type="number" min="1" :placeholder="t('months')" />
                        <label class="flex items-center gap-1 text-sm"><input v-model="plan.needs_approval" type="checkbox" />{{ t('needs approval') }}</label>
                        <Button size="sm" :disabled="plan.processing">{{ t('Add plan') }}</Button>
                    </form>
                    <InputError :message="plan.errors.code || plan.errors.value" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
