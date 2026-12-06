<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Invoice {
    id: number; invoice_no: string; customer_code: string; customer_name: string; type: string; status: string; issue_date: string; due_date: string;
    total_minor: number; vat_minor: number; paid_minor: number; credited_minor: number; written_off_minor: number; outstanding_minor: number;
}
const props = defineProps<{ invoices: Invoice[]; filters: { status: string; q: string } }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Invoices'), href: '/admin/billing' }];
const taka = (minor: number) => `৳${n((minor / 100).toFixed(2).replace(/\.00$/, ''))}`;
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';
const tone = (s: string) => (s === 'paid' ? 'default' : s === 'void' || s === 'written_off' ? 'secondary' : s === 'partial' ? 'outline' : 'destructive');

const find = useForm({ status: props.filters.status, q: props.filters.q });
const search = () => router.get(route('admin.billing'), { status: find.status || undefined, q: find.q || undefined }, { preserveState: true });
const generate = () => router.post(route('admin.billing.generate'), {}, { preserveScroll: true });

const manual = useForm({ customer_code: '', description: '', amount: '' });
const issue = () => manual.post(route('admin.billing.store'), { preserveScroll: true, onSuccess: () => manual.reset() });

const ask = (label: string): string | null => window.prompt(label);
const voidIt = (i: Invoice) => { const reason = ask(t('Reason for voiding')); if (reason) router.post(route('admin.billing.void', { invoice: i.id }), { reason }, { preserveScroll: true }); };
const credit = (i: Invoice) => {
    const amount = ask(t('Credit amount in taka'));
    const reason = amount ? ask(t('Reason')) : null;
    if (amount && reason) router.post(route('admin.billing.credit', { invoice: i.id }), { amount, reason }, { preserveScroll: true });
};
const writeOff = (i: Invoice) => { const reason = ask(t('Reason for writing off')); if (reason) router.post(route('admin.billing.write-off', { invoice: i.id }), { reason }, { preserveScroll: true }); };
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Invoices')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />
            <p v-if="errors.step_up" class="rounded-md border p-3 text-sm">{{ t('This needs a fresh password check. Confirm your password on the Staff page, then try again.') }}</p>

            <Card>
                <CardHeader class="flex-row items-center justify-between space-y-0"><CardTitle class="text-base">{{ t('Add a charge') }}</CardTitle><Button variant="outline" @click="generate">{{ t('Run billing now') }}</Button></CardHeader>
                <CardContent>
                    <form class="grid gap-3 md:grid-cols-4" @submit.prevent="issue">
                        <div class="grid gap-1"><Label>{{ t('Customer code') }}</Label><Input v-model="manual.customer_code" placeholder="C000001" /></div>
                        <div class="grid gap-1 md:col-span-2"><Label>{{ t('What for') }}</Label><Input v-model="manual.description" /></div>
                        <div class="grid gap-1"><Label>{{ t('Amount (taka)') }}</Label><Input v-model="manual.amount" inputmode="decimal" /></div>
                        <div class="md:col-span-4"><Button :disabled="manual.processing">{{ t('Issue invoice') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Invoices') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <form class="flex flex-wrap items-center gap-2 p-3" @submit.prevent="search">
                        <Input v-model="find.q" class="w-64" :placeholder="t('Invoice no, customer code or name')" />
                        <select v-model="find.status" :class="sel"><option value="">{{ t('Any status') }}</option><option v-for="s in ['issued', 'partial', 'paid', 'void', 'written_off']" :key="s" :value="s">{{ t(s) }}</option></select>
                        <Button size="sm" variant="outline">{{ t('Search') }}</Button>
                    </form>
                    <p v-if="!invoices.length" class="p-4 text-sm text-muted-foreground">{{ t('No invoices yet.') }}</p>
                    <table v-else class="w-full text-sm">
                        <thead class="border-b text-left text-muted-foreground">
                            <tr><th class="p-3">{{ t('Invoice') }}</th><th class="p-3">{{ t('Customer') }}</th><th class="p-3">{{ t('Due') }}</th><th class="p-3 text-right">{{ t('Total') }}</th><th class="p-3 text-right">{{ t('Owed') }}</th><th class="p-3">{{ t('Status') }}</th><th class="p-3" /></tr>
                        </thead>
                        <tbody>
                            <tr v-for="i in invoices" :key="i.id" class="border-b last:border-0">
                                <td class="p-3 font-mono text-xs">{{ i.invoice_no }}<div class="text-muted-foreground">{{ t(String(i.type)) }}</div></td>
                                <td class="p-3">{{ i.customer_name }}<div class="text-xs text-muted-foreground">{{ i.customer_code }}</div></td>
                                <td class="p-3">{{ i.due_date }}</td>
                                <td class="p-3 text-right">{{ taka(i.total_minor) }}<div v-if="i.vat_minor" class="text-xs text-muted-foreground">VAT {{ taka(i.vat_minor) }}</div></td>
                                <td class="p-3 text-right">{{ taka(i.outstanding_minor) }}</td>
                                <td class="p-3"><Badge :variant="tone(i.status)">{{ t(String(i.status)) }}</Badge></td>
                                <td class="space-x-1 p-3 text-right">
                                    <Button v-if="i.outstanding_minor > 0 && ['issued', 'partial'].includes(i.status)" size="sm" variant="ghost" @click="credit(i)">{{ t('Credit') }}</Button>
                                    <Button v-if="['issued', 'partial', 'paid'].includes(i.status)" size="sm" variant="ghost" @click="voidIt(i)">{{ t('Void') }}</Button>
                                    <Button v-if="i.outstanding_minor > 0 && ['issued', 'partial'].includes(i.status)" size="sm" variant="ghost" @click="writeOff(i)">{{ t('Write off') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
