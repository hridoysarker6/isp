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
import { computed, ref } from 'vue';

interface Row { id: number; date: string; category: string; amount_minor: number; account: string; vendor: string | null; note: string | null; status: string; has_receipt: boolean; entered_by: string | null; decision_note: string | null }
interface Category { id: number; code: string; name: string; is_active: boolean }
interface Report {
    from: string; to: string; by_category: { category: string; count: number; amount_minor: number }[];
    months: { month: string; revenue_minor: number; cost_minor: number; profit_minor: number }[];
    profit: { revenue_minor: number; deductions_minor: number; direct_costs_minor: number; running_costs_minor: number; profit_minor: number };
}
const props = defineProps<{
    list: { rows: Row[]; pending: number; pending_minor: number; can_approve: boolean }; report: Report | null; categories: Category[];
    accounts: { id: number; code: string; name: string }[]; filters: { from: string; to: string; status: string; category: number }; today: string;
}>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const perms = computed(() => (page.props.permissions as string[]) ?? []);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Expenses'), href: '/admin/expenses' }];
const money = (minor: number) => '৳' + n(minor / 100);
const active = computed(() => props.categories.filter((c) => c.is_active));

const form = useForm({ category_id: '' as number | '', amount: '' as number | '', money_account_id: (props.accounts[0]?.id ?? '') as number | '', expense_date: props.today, vendor: '', note: '', receipt: null as File | null });
const save = () => form.post(route('admin.expenses.store'), { forceFormData: true, preserveScroll: true, onSuccess: () => form.reset('amount', 'vendor', 'note', 'receipt') });
const onFile = (e: Event) => { form.receipt = (e.target as HTMLInputElement).files?.[0] ?? null; };

const filter = useForm({ from: props.filters.from, to: props.filters.to, status: props.filters.status, category: props.filters.category || '' });
const apply = () => router.get(route('admin.expenses'), { ...filter.data() }, { preserveScroll: true, preserveState: true });
const csvUrl = computed(() => route('admin.expenses.csv') + '?from=' + props.filters.from + '&to=' + props.filters.to);

const approve = (id: number) => router.post(route('admin.expenses.approve', { expense: id }), {}, { preserveScroll: true });
const reject = (id: number) => { const reason = prompt(t('Why is it rejected?')); if (reason) router.post(route('admin.expenses.reject', { expense: id }), { reason }, { preserveScroll: true }); };
const cancel = (id: number) => { const reason = prompt(t('Why is it cancelled?')); if (reason) router.post(route('admin.expenses.void', { expense: id }), { reason }, { preserveScroll: true }); };

const newCategory = ref('');
const addCategory = () => { if (newCategory.value.trim()) router.post(route('admin.expense-categories.add'), { name: newCategory.value }, { preserveScroll: true, onSuccess: () => (newCategory.value = '') }); };
const toggleCategory = (id: number) => router.post(route('admin.expense-categories.toggle', { category: id }), {}, { preserveScroll: true });
const maxCat = computed(() => Math.max(1, ...(props.report?.by_category.map((c) => c.amount_minor) ?? [1])));
const maxMonth = computed(() => Math.max(1, ...(props.report?.months.flatMap((m) => [m.revenue_minor, m.cost_minor]) ?? [1])));
const tone = (s: string) => (s === 'approved' ? 'secondary' : s === 'pending' ? 'outline' : 'destructive');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Expenses')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />
            <StepUpCard />

            <Card v-if="list.pending > 0 && list.can_approve" class="border-amber-500">
                <CardContent class="p-3 text-sm">{{ t('Waiting for your approval') }}: {{ n(list.pending) }} ({{ money(list.pending_minor) }})</CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Add an expense') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="save">
                        <label class="space-y-1"><span>{{ t('Category') }}</span>
                            <select v-model="form.category_id" required class="w-full rounded-md border bg-background px-2 py-2"><option value="" disabled>—</option><option v-for="c in active" :key="c.id" :value="c.id">{{ t(c.name) }}</option></select>
                            <InputError :message="errors.category_id" /></label>
                        <label class="space-y-1"><span>{{ t('Amount') }} (৳)</span><Input v-model="form.amount" type="number" step="0.01" min="0.01" required /><InputError :message="errors.amount" /></label>
                        <label class="space-y-1"><span>{{ t('Paid from') }}</span>
                            <select v-model="form.money_account_id" required class="w-full rounded-md border bg-background px-2 py-2"><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                        <label class="space-y-1"><span>{{ t('Date') }}</span><Input v-model="form.expense_date" type="date" :max="today" required /><InputError :message="errors.expense_date" /></label>
                        <label class="space-y-1"><span>{{ t('Paid to (vendor)') }}</span><Input v-model="form.vendor" maxlength="120" /></label>
                        <label class="space-y-1 sm:col-span-2"><span>{{ t('Note') }}</span><Input v-model="form.note" maxlength="255" /></label>
                        <label class="space-y-1"><span>{{ t('Receipt photo or PDF') }}</span><input type="file" accept=".jpg,.jpeg,.png,.pdf" class="w-full text-xs" @change="onFile" /><InputError :message="errors.receipt" /></label>
                        <div class="flex items-end"><Button type="submit" :disabled="form.processing">{{ t('Save expense') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <Card v-if="report">
                <CardHeader><CardTitle class="text-base">{{ t('Profit and loss') }} ({{ report.from }} → {{ report.to }})</CardTitle></CardHeader>
                <CardContent class="space-y-4 text-sm">
                    <div class="grid gap-3 sm:grid-cols-5">
                        <div class="rounded-md border p-3"><div class="text-muted-foreground">{{ t('Income') }}</div><div class="text-lg font-semibold">{{ money(report.profit.revenue_minor) }}</div></div>
                        <div class="rounded-md border p-3"><div class="text-muted-foreground">{{ t('Discounts & write-offs') }}</div><div class="text-lg font-semibold">−{{ money(report.profit.deductions_minor) }}</div></div>
                        <div class="rounded-md border p-3"><div class="text-muted-foreground">{{ t('Commission & gateway fees') }}</div><div class="text-lg font-semibold">−{{ money(report.profit.direct_costs_minor) }}</div></div>
                        <div class="rounded-md border p-3"><div class="text-muted-foreground">{{ t('Running costs') }}</div><div class="text-lg font-semibold">−{{ money(report.profit.running_costs_minor) }}</div></div>
                        <div class="rounded-md border p-3" :class="report.profit.profit_minor < 0 ? 'border-destructive' : 'border-emerald-600'"><div class="text-muted-foreground">{{ report.profit.profit_minor < 0 ? t('Loss') : t('Profit') }}</div><div class="text-lg font-semibold">{{ money(report.profit.profit_minor) }}</div></div>
                    </div>
                    <div v-if="report.by_category.length">
                        <h3 class="mb-2 font-medium">{{ t('Where the money went') }}</h3>
                        <div v-for="c in report.by_category" :key="c.category" class="mb-1 flex items-center gap-2">
                            <span class="w-40 truncate">{{ t(c.category) }}</span>
                            <div class="h-3 flex-1 rounded bg-muted"><div class="h-3 rounded bg-primary" :style="{ width: (c.amount_minor / maxCat) * 100 + '%' }" /></div>
                            <span class="w-28 text-right">{{ money(c.amount_minor) }}</span>
                        </div>
                    </div>
                    <div v-if="report.months.length">
                        <h3 class="mb-2 font-medium">{{ t('Income and cost by month') }}</h3>
                        <div v-for="m in report.months" :key="m.month" class="mb-2">
                            <div class="flex justify-between"><span>{{ m.month }}</span><span :class="m.profit_minor < 0 ? 'text-destructive' : ''">{{ money(m.profit_minor) }}</span></div>
                            <div class="h-2 rounded bg-muted"><div class="h-2 rounded bg-emerald-600" :style="{ width: (m.revenue_minor / maxMonth) * 100 + '%' }" /></div>
                            <div class="mt-0.5 h-2 rounded bg-muted"><div class="h-2 rounded bg-amber-500" :style="{ width: (m.cost_minor / maxMonth) * 100 + '%' }" /></div>
                        </div>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Expenses') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <form class="flex flex-wrap items-end gap-2" @submit.prevent="apply">
                        <Input v-model="filter.from" type="date" class="w-40" /><Input v-model="filter.to" type="date" class="w-40" />
                        <select v-model="filter.status" class="rounded-md border bg-background px-2 py-2"><option value="">{{ t('Any status') }}</option><option value="pending">{{ t('pending') }}</option><option value="approved">{{ t('approved') }}</option><option value="rejected">{{ t('rejected') }}</option><option value="void">{{ t('void') }}</option></select>
                        <select v-model="filter.category" class="rounded-md border bg-background px-2 py-2"><option value="">{{ t('All categories') }}</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ t(c.name) }}</option></select>
                        <Button type="submit" variant="outline">{{ t('Show') }}</Button>
                        <a :href="csvUrl" class="text-primary underline">CSV</a>
                    </form>
                    <p v-if="!list.rows.length" class="text-muted-foreground">{{ t('No expenses in this range.') }}</p>
                    <table v-else class="w-full">
                        <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Date') }}</th><th>{{ t('Category') }}</th><th>{{ t('Paid to (vendor)') }}</th><th>{{ t('Paid from') }}</th><th class="text-right">{{ t('Amount') }}</th><th>{{ t('Status') }}</th><th /></tr></thead>
                        <tbody>
                            <tr v-for="r in list.rows" :key="r.id" class="border-t align-top">
                                <td class="py-1">{{ r.date }}</td>
                                <td>{{ t(r.category) }}<div v-if="r.note" class="text-xs text-muted-foreground">{{ r.note }}</div></td>
                                <td>{{ r.vendor }}<div v-if="r.entered_by" class="text-xs text-muted-foreground">{{ r.entered_by }}</div></td>
                                <td>{{ r.account }}</td>
                                <td class="text-right">{{ money(r.amount_minor) }}</td>
                                <td><Badge :variant="tone(r.status)">{{ t(r.status) }}</Badge><div v-if="r.decision_note" class="text-xs text-muted-foreground">{{ r.decision_note }}</div></td>
                                <td class="space-x-2 whitespace-nowrap text-right">
                                    <a v-if="r.has_receipt" :href="route('admin.expenses.receipt', { expense: r.id })" target="_blank" class="text-primary underline">{{ t('Receipt') }}</a>
                                    <template v-if="list.can_approve && r.status === 'pending'"><Button size="sm" @click="approve(r.id)">{{ t('Approve') }}</Button><Button size="sm" variant="outline" @click="reject(r.id)">{{ t('Reject') }}</Button></template>
                                    <Button v-if="list.can_approve && r.status === 'approved'" size="sm" variant="outline" @click="cancel(r.id)">{{ t('Cancel') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card v-if="perms.includes('org.manage')">
                <CardHeader><CardTitle class="text-base">{{ t('Cost categories') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <div class="flex flex-wrap gap-2">
                        <Button v-for="c in categories" :key="c.id" size="sm" :variant="c.is_active ? 'secondary' : 'outline'" :disabled="c.code === 'other'" @click="toggleCategory(c.id)">{{ t(c.name) }}{{ c.is_active ? '' : ' (' + t('off') + ')' }}</Button>
                    </div>
                    <form class="flex gap-2" @submit.prevent="addCategory"><Input v-model="newCategory" maxlength="80" :placeholder="t('New category')" class="max-w-xs" /><Button type="submit" variant="outline">{{ t('Add') }}</Button></form>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
