<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';

interface Income { from: string; to: string; lines: Record<string, number>; collected: { method: string; account: string; count: number; amount_minor: number }[] }
interface Recv { buckets: Record<string, number>; rows: { customer_code: string; customer_name: string; owed_minor: number; oldest_due: string }[] }
interface Stmt { customer?: { code: string; name: string }; rows?: { date: string; label: string; delta: number; balance_minor: number }[]; balance_minor?: number; error?: string }
const props = defineProps<{ income: Income; receivables: Recv; statement: Stmt | null; filters: { from: string; to: string; customer: string }; hasLedger: boolean }>();

const { t, n } = useI18n();
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Reports'), href: '/admin/reports' }];
const taka = (minor: number) => `৳${n((minor / 100).toFixed(2).replace(/\.00$/, ''))}`;
const f = useForm({ from: props.filters.from, to: props.filters.to, customer: props.filters.customer });
const go = () => router.get(route('admin.reports'), { from: f.from, to: f.to, customer: f.customer || undefined }, { preserveState: true });
const labels: Record<string, string> = {
    subscription_revenue: 'Subscription revenue', connection_fee_revenue: 'Connection fees', late_fee_revenue: 'Late fees', bad_debt_recovered: 'Recovered after write-off',
    discounts_given: 'Discounts given', written_off: 'Written off', vat_collected: 'VAT collected', advance_unearned_added: 'Paid in advance (not yet earned)',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Reports')" />
        <div class="space-y-6 p-4">
            <form class="flex flex-wrap items-end gap-2" @submit.prevent="go">
                <div class="grid gap-1"><Label>{{ t('From') }}</Label><Input v-model="f.from" type="date" /></div>
                <div class="grid gap-1"><Label>{{ t('To') }}</Label><Input v-model="f.to" type="date" /></div>
                <div class="grid gap-1"><Label>{{ t('Customer statement (code)') }}</Label><Input v-model="f.customer" placeholder="C000001" /></div>
                <Button size="sm">{{ t('Show') }}</Button>
            </form>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Income') }} {{ income.from }} – {{ income.to }}</CardTitle></CardHeader>
                <CardContent>
                    <p v-if="!hasLedger" class="text-sm text-muted-foreground">{{ t('Nothing has been billed yet.') }}</p>
                    <table class="w-full text-sm"><tbody>
                        <tr v-for="(v, k) in income.lines" :key="k" class="border-b last:border-0"><td class="p-2">{{ t(labels[k] ?? k) }}</td><td class="p-2 text-right">{{ taka(v) }}</td></tr>
                    </tbody></table>
                    <h3 class="mt-4 text-sm font-medium">{{ t('Collected') }}</h3>
                    <p v-if="!income.collected.length" class="text-sm text-muted-foreground">{{ t('No payments in this period.') }}</p>
                    <table v-else class="w-full text-sm"><tbody>
                        <tr v-for="c in income.collected" :key="c.method + c.account" class="border-b last:border-0"><td class="p-2">{{ c.account }} <span class="text-xs text-muted-foreground">{{ t(String(c.method)) }}</span></td><td class="p-2">{{ n(c.count) }}</td><td class="p-2 text-right">{{ taka(c.amount_minor) }}</td></tr>
                    </tbody></table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Who owes money') }}</CardTitle></CardHeader>
                <CardContent>
                    <div class="mb-3 grid grid-cols-2 gap-2 md:grid-cols-4">
                        <div v-for="(v, k) in receivables.buckets" :key="k" class="rounded-md border p-2 text-sm"><div class="text-xs text-muted-foreground">{{ k }}</div>{{ taka(v) }}</div>
                    </div>
                    <table class="w-full text-sm"><tbody>
                        <tr v-for="r in receivables.rows" :key="r.customer_code" class="border-b last:border-0"><td class="p-2">{{ r.customer_name }} <span class="text-xs text-muted-foreground">{{ r.customer_code }}</span></td><td class="p-2 text-xs">{{ t('oldest due') }} {{ r.oldest_due }}</td><td class="p-2 text-right">{{ taka(r.owed_minor) }}</td></tr>
                    </tbody></table>
                </CardContent>
            </Card>

            <Card v-if="statement">
                <CardHeader><CardTitle class="text-base">{{ t('Statement') }} {{ statement.customer?.name }} {{ statement.customer?.code }}</CardTitle></CardHeader>
                <CardContent>
                    <p v-if="statement.error" class="text-sm text-destructive">{{ statement.error }}</p>
                    <table v-else class="w-full text-sm"><tbody>
                        <tr v-for="(r, i) in statement.rows" :key="i" class="border-b last:border-0"><td class="p-2 text-xs">{{ r.date }}</td><td class="p-2">{{ r.label }}</td><td class="p-2 text-right">{{ taka(r.delta) }}</td><td class="p-2 text-right">{{ taka(r.balance_minor) }}</td></tr>
                        <tr><td colspan="3" class="p-2 font-medium">{{ t('Balance (positive = customer owes)') }}</td><td class="p-2 text-right font-medium">{{ taka(statement.balance_minor ?? 0) }}</td></tr>
                    </tbody></table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
