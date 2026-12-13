<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import StepUpCard from '@/components/StepUpCard.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { codeLabel } from '@/lib/labels';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Row { id: number; date: string; type: string; name: string; quantity: number; amount_minor: number; account: string; supplier: string | null; zone: string | null; pop: string | null; router: string | null; note: string | null; status: string; entered_by: string | null; decision_note: string | null }
interface Summary {
    total_minor: number; by_type: { type: string; items: number; amount_minor: number }[];
    by_zone: { zone: string | null; since: string; invested_minor: number; collected_minor: number | null; recovered_pct: number | null }[];
}
const props = defineProps<{
    list: { rows: Row[]; pending: number; pending_minor: number; can_approve: boolean }; summary: Summary | null; types: string[];
    accounts: { id: number; code: string; name: string }[]; zones: { id: number; name: string }[]; pops: { id: number; zone_id: number; name: string }[];
    routers: { id: number; pop_id: number | null; name: string }[]; filters: { status: string; type: string; zone: number }; today: string;
}>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Investments'), href: '/admin/investments' }];
const money = (minor: number) => '৳' + n(minor / 100);

const form = useForm({
    asset_type: 'router', name: '', quantity: 1 as number | '', amount: '' as number | '', money_account_id: (props.accounts[0]?.id ?? '') as number | '', purchase_date: props.today,
    supplier: '', zone_id: '' as number | '', pop_id: '' as number | '', router_id: '' as number | '', note: '',
});
const popsHere = computed(() => props.pops.filter((p) => form.zone_id === '' || p.zone_id === form.zone_id));
const routersHere = computed(() => props.routers.filter((r) => form.pop_id === '' || r.pop_id === form.pop_id));
const save = () => form.post(route('admin.investments.store'), { preserveScroll: true, onSuccess: () => form.reset('name', 'amount', 'supplier', 'note', 'quantity') });

const filter = useForm({ status: props.filters.status, type: props.filters.type, zone: props.filters.zone || '' });
const apply = () => router.get(route('admin.investments'), { ...filter.data() }, { preserveScroll: true, preserveState: true });

const approve = (id: number) => router.post(route('admin.investments.approve', { investment: id }), {}, { preserveScroll: true });
const reject = (id: number) => { const reason = prompt(t('Why is it rejected?')); if (reason) router.post(route('admin.investments.reject', { investment: id }), { reason }, { preserveScroll: true }); };
const cancel = (id: number) => { const reason = prompt(t('Why is it cancelled?')); if (reason) router.post(route('admin.investments.void', { investment: id }), { reason }, { preserveScroll: true }); };
const maxType = computed(() => Math.max(1, ...(props.summary?.by_type.map((c) => c.amount_minor) ?? [1])));
const tone = (s: string) => (s === 'approved' ? 'secondary' : s === 'pending' ? 'outline' : 'destructive');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Investments')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />
            <StepUpCard />

            <Card v-if="list.pending > 0 && list.can_approve" class="border-amber-500">
                <CardContent class="p-3 text-sm">{{ t('Waiting for your approval') }}: {{ n(list.pending) }} ({{ money(list.pending_minor) }})</CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Record a purchase of equipment') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="save">
                        <label class="space-y-1"><span>{{ t('Kind') }}</span>
                            <select v-model="form.asset_type" class="w-full rounded-md border bg-background px-2 py-2"><option v-for="k in types" :key="k" :value="k">{{ t(codeLabel('asset_' + k)) }}</option></select></label>
                        <label class="space-y-1 sm:col-span-2"><span>{{ t('Name') }}</span><Input v-model="form.name" maxlength="120" required /><InputError :message="errors.name" /></label>
                        <label class="space-y-1"><span>{{ t('Quantity') }}</span><Input v-model="form.quantity" type="number" min="1" required /></label>
                        <label class="space-y-1"><span>{{ t('Total price') }} (৳)</span><Input v-model="form.amount" type="number" step="0.01" min="0.01" required /><InputError :message="errors.amount" /></label>
                        <label class="space-y-1"><span>{{ t('Paid from') }}</span>
                            <select v-model="form.money_account_id" required class="w-full rounded-md border bg-background px-2 py-2"><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                        <label class="space-y-1"><span>{{ t('Date') }}</span><Input v-model="form.purchase_date" type="date" :max="today" required /><InputError :message="errors.purchase_date" /></label>
                        <label class="space-y-1"><span>{{ t('Supplier') }}</span><Input v-model="form.supplier" maxlength="120" /></label>
                        <label class="space-y-1"><span>{{ t('Zone') }}</span>
                            <select v-model="form.zone_id" class="w-full rounded-md border bg-background px-2 py-2"><option value="">—</option><option v-for="z in zones" :key="z.id" :value="z.id">{{ z.name }}</option></select></label>
                        <label class="space-y-1"><span>POP</span>
                            <select v-model="form.pop_id" class="w-full rounded-md border bg-background px-2 py-2"><option value="">—</option><option v-for="p in popsHere" :key="p.id" :value="p.id">{{ p.name }}</option></select></label>
                        <label class="space-y-1"><span>{{ t('Router') }}</span>
                            <select v-model="form.router_id" class="w-full rounded-md border bg-background px-2 py-2"><option value="">—</option><option v-for="r in routersHere" :key="r.id" :value="r.id">{{ r.name }}</option></select></label>
                        <label class="space-y-1 sm:col-span-2"><span>{{ t('Note') }}</span><Input v-model="form.note" maxlength="255" /></label>
                        <div class="flex items-end"><Button type="submit" :disabled="form.processing">{{ t('Save purchase') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <Card v-if="summary">
                <CardHeader><CardTitle class="text-base">{{ t('Total invested') }}: {{ money(summary.total_minor) }}</CardTitle></CardHeader>
                <CardContent class="space-y-4 text-sm">
                    <div v-if="summary.by_type.length">
                        <h3 class="mb-2 font-medium">{{ t('By kind') }}</h3>
                        <div v-for="c in summary.by_type" :key="c.type" class="mb-1 flex items-center gap-2">
                            <span class="w-32 truncate">{{ t(codeLabel('asset_' + c.type)) }} ({{ n(c.items) }})</span>
                            <div class="h-3 flex-1 rounded bg-muted"><div class="h-3 rounded bg-primary" :style="{ width: (c.amount_minor / maxType) * 100 + '%' }" /></div>
                            <span class="w-28 text-right">{{ money(c.amount_minor) }}</span>
                        </div>
                    </div>
                    <div v-if="summary.by_zone.length">
                        <h3 class="mb-2 font-medium">{{ t('Money in versus money collected, by zone') }}</h3>
                        <table class="w-full">
                            <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Zone') }}</th><th>{{ t('Since') }}</th><th class="text-right">{{ t('Invested') }}</th><th class="text-right">{{ t('Collected since') }}</th><th class="text-right">{{ t('Recovered') }}</th></tr></thead>
                            <tbody>
                                <tr v-for="z in summary.by_zone" :key="(z.zone ?? '') + z.since" class="border-t">
                                    <td class="py-1">{{ z.zone ?? t('No zone') }}</td><td>{{ z.since }}</td><td class="text-right">{{ money(z.invested_minor) }}</td>
                                    <td class="text-right">{{ z.collected_minor === null ? '—' : money(z.collected_minor) }}</td><td class="text-right">{{ z.recovered_pct === null ? '—' : z.recovered_pct + '%' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Purchases') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <form class="flex flex-wrap items-end gap-2" @submit.prevent="apply">
                        <select v-model="filter.status" class="rounded-md border bg-background px-2 py-2"><option value="">{{ t('Any status') }}</option><option value="pending">{{ t('pending') }}</option><option value="approved">{{ t('approved') }}</option><option value="rejected">{{ t('rejected') }}</option><option value="void">{{ t('void') }}</option></select>
                        <select v-model="filter.type" class="rounded-md border bg-background px-2 py-2"><option value="">{{ t('All kinds') }}</option><option v-for="k in types" :key="k" :value="k">{{ t(codeLabel('asset_' + k)) }}</option></select>
                        <select v-model="filter.zone" class="rounded-md border bg-background px-2 py-2"><option value="">{{ t('All zones') }}</option><option v-for="z in zones" :key="z.id" :value="z.id">{{ z.name }}</option></select>
                        <Button type="submit" variant="outline">{{ t('Show') }}</Button>
                    </form>
                    <p v-if="!list.rows.length" class="text-muted-foreground">{{ t('No purchases yet.') }}</p>
                    <table v-else class="w-full">
                        <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Date') }}</th><th>{{ t('Item') }}</th><th>{{ t('Placed at') }}</th><th>{{ t('Paid from') }}</th><th class="text-right">{{ t('Amount') }}</th><th>{{ t('Status') }}</th><th /></tr></thead>
                        <tbody>
                            <tr v-for="r in list.rows" :key="r.id" class="border-t align-top">
                                <td class="py-1">{{ r.date }}</td>
                                <td>{{ r.name }} × {{ n(r.quantity) }}<div class="text-xs text-muted-foreground">{{ t(codeLabel('asset_' + r.type)) }}<span v-if="r.supplier"> · {{ r.supplier }}</span></div><div v-if="r.note" class="text-xs text-muted-foreground">{{ r.note }}</div></td>
                                <td>{{ [r.zone, r.pop, r.router].filter(Boolean).join(' / ') || '—' }}</td>
                                <td>{{ r.account }}</td>
                                <td class="text-right">{{ money(r.amount_minor) }}</td>
                                <td><Badge :variant="tone(r.status)">{{ t(r.status) }}</Badge><div v-if="r.decision_note" class="text-xs text-muted-foreground">{{ r.decision_note }}</div></td>
                                <td class="space-x-2 whitespace-nowrap text-right">
                                    <template v-if="list.can_approve && r.status === 'pending'"><Button size="sm" @click="approve(r.id)">{{ t('Approve') }}</Button><Button size="sm" variant="outline" @click="reject(r.id)">{{ t('Reject') }}</Button></template>
                                    <Button v-if="list.can_approve && r.status === 'approved'" size="sm" variant="outline" @click="cancel(r.id)">{{ t('Cancel') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
