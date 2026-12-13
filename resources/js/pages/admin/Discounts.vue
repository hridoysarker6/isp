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
import { computed } from 'vue';

interface Row { id: number; customer: string; type: string; value: number; valid_from: string; valid_to: string | null; reason: string; approver: string | null; state: string }
const props = defineProps<{ discounts: Row[]; today: string }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Discounts'), href: '/admin/discounts' }];
const size = (r: Row) => (r.type === 'percent' ? `${n(r.value / 100)}%` : '৳' + n(r.value / 100));

const form = useForm({ customer_code: '', type: 'percent', amount: '' as number | '', valid_from: props.today, valid_to: '', reason: '' });
const save = () => form.post(route('admin.discounts.store'), { preserveScroll: true, onSuccess: () => form.reset('customer_code', 'amount', 'valid_to', 'reason') });
const stop = (r: Row) => { if (confirm(t('Stop this discount?'))) router.post(route('admin.discounts.stop', { discount: r.id }), {}, { preserveScroll: true }); };
const tone = (s: string) => (s === 'running' ? 'secondary' : s === 'stopped' ? 'destructive' : 'outline');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Discounts')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.discount || errors.user" />

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Give a discount') }}</CardTitle></CardHeader>
                <CardContent class="text-sm">
                    <form class="grid grid-cols-2 gap-3 md:grid-cols-3" @submit.prevent="save">
                        <label>{{ t('Customer code') }}<Input v-model="form.customer_code" required maxlength="40" /><InputError :message="form.errors.customer_code" /></label>
                        <label>{{ t('Kind') }}<select v-model="form.type" class="block w-full rounded-md border bg-background px-2 py-2"><option value="percent">{{ t('Percent of the bill') }}</option><option value="fixed">{{ t('Fixed taka off each bill') }}</option></select></label>
                        <label>{{ form.type === 'percent' ? t('Percent') : t('Taka') }}<Input v-model="form.amount" type="number" step="0.01" min="0.01" required /><InputError :message="form.errors.amount" /></label>
                        <label>{{ t('From') }}<Input v-model="form.valid_from" type="date" required /></label>
                        <label>{{ t('Until (optional)') }}<Input v-model="form.valid_to" type="date" /><InputError :message="form.errors.valid_to" /></label>
                        <label>{{ t('Why') }}<Input v-model="form.reason" required maxlength="255" /><InputError :message="form.errors.reason" /></label>
                        <Button type="submit" class="col-span-2 md:col-span-3" :disabled="form.processing">{{ t('Give discount') }}</Button>
                    </form>
                    <p class="mt-2 text-xs text-muted-foreground">{{ t('Above your own limit, the request goes to Approvals and is given when someone with a higher limit approves it.') }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Discounts') }}</CardTitle></CardHeader>
                <CardContent class="text-sm">
                    <p v-if="!discounts.length" class="text-muted-foreground">{{ t('No discount yet.') }}</p>
                    <table v-else class="w-full">
                        <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Customer') }}</th><th class="text-right">{{ t('Size') }}</th><th>{{ t('Period') }}</th><th>{{ t('Why') }}</th><th>{{ t('Status') }}</th><th /></tr></thead>
                        <tbody>
                            <tr v-for="r in discounts" :key="r.id" class="border-t align-top">
                                <td class="py-1">{{ r.customer }}<div v-if="r.approver" class="text-xs text-muted-foreground">{{ r.approver }}</div></td>
                                <td class="text-right">{{ size(r) }}</td><td>{{ r.valid_from }} → {{ r.valid_to ?? '…' }}</td><td>{{ r.reason }}</td>
                                <td><Badge :variant="tone(r.state)">{{ t(codeLabel('discount_' + r.state)) }}</Badge></td>
                                <td class="text-right"><Button v-if="r.state === 'running' || r.state === 'scheduled'" size="sm" variant="outline" @click="stop(r)">{{ t('Stop') }}</Button></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
