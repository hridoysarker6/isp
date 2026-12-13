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

interface Plan { id: number; name: string; price_minor: number; uptime_minutes: number; data_mb: number | null; profile: string; is_active: boolean; unused: number; sold: number; revenue_minor: number }
interface Voucher { id: number; code: string | null; plan: string; status: string; price_minor: number | null; sold_at: string | null; seller: string | null; note: string | null }
interface Sold { code: string; plan: string; price_minor: number; uptime_minutes: number; data_mb: number | null }
const props = defineProps<{
    plans: Plan[]; vouchers: Voucher[]; codes: string[]; sold: Sold | null; accounts: { id: number; name: string }[]; routers: { id: number; name: string }[];
    can: { manage: boolean; sell: boolean }; filters: { status: string; plan: number };
}>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Hotspot vouchers'), href: '/admin/vouchers' }];
const money = (minor: number) => '৳' + n(minor / 100);
const mins = (m: number) => (m % 1440 === 0 ? `${m / 1440} ${t('days')}` : m % 60 === 0 ? `${m / 60} ${t('hours')}` : `${m} ${t('minutes')}`);
const active = computed(() => props.plans.filter((p) => p.is_active));

const plan = useForm({ name: '', price: '' as number | '', uptime_minutes: '' as number | '', data_mb: '' as number | '', profile: 'default' });
const savePlan = () => plan.post(route('admin.vouchers.plans'), { preserveScroll: true, onSuccess: () => plan.reset('name', 'price', 'uptime_minutes', 'data_mb') });
const batch = useForm({ plan_id: '' as number | '', router_id: (props.routers[0]?.id ?? '') as number | '', quantity: 50 as number | '' });
const makeBatch = () => batch.post(route('admin.vouchers.batches'), { preserveScroll: true });
const sell = useForm({ plan_id: '' as number | '', money_account_id: (props.accounts[0]?.id ?? '') as number | '', note: '' });
const doSell = () => sell.post(route('admin.vouchers.sell'), { preserveScroll: true, onSuccess: () => sell.reset('note') });
const toggle = (p: Plan) => router.post(route('admin.vouchers.plan-active', { plan: p.id }), { active: !p.is_active }, { preserveScroll: true });
const cancel = (v: Voucher) => { const reason = prompt(t('Why is this voucher cancelled?')); if (reason) router.post(route('admin.vouchers.void', { voucher: v.id }), { reason }, { preserveScroll: true }); };
const filter = useForm({ status: props.filters.status, plan: props.filters.plan || '' });
const apply = () => router.get(route('admin.vouchers'), { ...filter.data() }, { preserveScroll: true, preserveState: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Hotspot vouchers')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.voucher" />
            <InputError :message="errors.user" />

            <Card v-if="sold">
                <CardHeader><CardTitle class="text-base">{{ t('Give the customer this code') }}</CardTitle></CardHeader>
                <CardContent class="text-sm">
                    <div class="font-mono text-3xl tracking-widest">{{ sold.code }}</div>
                    <div class="text-muted-foreground">{{ sold.plan }} · {{ money(sold.price_minor) }} · {{ mins(sold.uptime_minutes) }}<span v-if="sold.data_mb"> · {{ n(sold.data_mb) }} MB</span></div>
                    <p class="mt-1 text-xs text-muted-foreground">{{ t('The code is the username and the password.') }}</p>
                </CardContent>
            </Card>

            <Card v-if="can.manage && codes.length">
                <CardHeader><CardTitle class="text-base">{{ t('New unsold codes (print these)') }}</CardTitle></CardHeader>
                <CardContent><div class="grid grid-cols-2 gap-2 font-mono text-sm md:grid-cols-4"><span v-for="c in codes" :key="c" class="rounded border px-2 py-1">{{ c }}</span></div></CardContent>
            </Card>

            <Card v-if="can.sell">
                <CardHeader><CardTitle class="text-base">{{ t('Sell a voucher') }}</CardTitle></CardHeader>
                <CardContent class="text-sm">
                    <form class="flex flex-wrap items-end gap-3" @submit.prevent="doSell">
                        <label>{{ t('Plan') }}<select v-model="sell.plan_id" required class="block rounded-md border bg-background px-2 py-2"><option value="" disabled>—</option><option v-for="p in active" :key="p.id" :value="p.id" :disabled="!p.unused">{{ p.name }} · {{ money(p.price_minor) }} ({{ n(p.unused) }} {{ t('left') }})</option></select></label>
                        <label>{{ t('Money went into') }}<select v-model="sell.money_account_id" required class="block rounded-md border bg-background px-2 py-2"><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                        <label>{{ t('Note') }}<Input v-model="sell.note" maxlength="255" /></label>
                        <Button type="submit" :disabled="sell.processing">{{ t('Sell') }}</Button>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Plans') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <p v-if="!plans.length" class="text-muted-foreground">{{ t('No voucher plan yet.') }}</p>
                    <table v-else class="w-full">
                        <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Name') }}</th><th class="text-right">{{ t('Price') }}</th><th>{{ t('Online time') }}</th><th>{{ t('Data') }}</th><th class="text-right">{{ t('Unsold') }}</th><th class="text-right">{{ t('Sold') }}</th><th class="text-right">{{ t('Revenue') }}</th><th /></tr></thead>
                        <tbody>
                            <tr v-for="p in plans" :key="p.id" class="border-t">
                                <td class="py-1">{{ p.name }} <Badge v-if="!p.is_active" variant="outline">{{ t('stopped') }}</Badge><div class="text-xs text-muted-foreground">{{ p.profile }}</div></td>
                                <td class="text-right">{{ money(p.price_minor) }}</td><td>{{ mins(p.uptime_minutes) }}</td><td>{{ p.data_mb ? n(p.data_mb) + ' MB' : '—' }}</td>
                                <td class="text-right">{{ n(p.unused) }}</td><td class="text-right">{{ n(p.sold) }}</td><td class="text-right">{{ money(p.revenue_minor) }}</td>
                                <td class="text-right"><Button v-if="can.manage" size="sm" variant="outline" @click="toggle(p)">{{ p.is_active ? t('Stop') : t('Start') }}</Button></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <div v-if="can.manage" class="grid gap-6 md:grid-cols-2">
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Add a plan') }}</CardTitle></CardHeader>
                    <CardContent class="text-sm">
                        <form class="grid grid-cols-2 gap-3" @submit.prevent="savePlan">
                            <label class="col-span-2">{{ t('Name') }}<Input v-model="plan.name" required maxlength="80" /><InputError :message="plan.errors.name" /></label>
                            <label>{{ t('Price') }} (৳)<Input v-model="plan.price" type="number" step="0.01" min="1" required /><InputError :message="plan.errors.price" /></label>
                            <label>{{ t('Online time (minutes)') }}<Input v-model="plan.uptime_minutes" type="number" min="1" required /><InputError :message="plan.errors.uptime_minutes" /></label>
                            <label>{{ t('Data limit (MB, optional)') }}<Input v-model="plan.data_mb" type="number" min="1" /></label>
                            <label>{{ t('Router hotspot profile') }}<Input v-model="plan.profile" maxlength="60" /></label>
                            <Button type="submit" class="col-span-2" :disabled="plan.processing">{{ t('Add plan') }}</Button>
                        </form>
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Make a batch of codes') }}</CardTitle></CardHeader>
                    <CardContent class="text-sm">
                        <form class="grid grid-cols-2 gap-3" @submit.prevent="makeBatch">
                            <label>{{ t('Plan') }}<select v-model="batch.plan_id" required class="block w-full rounded-md border bg-background px-2 py-2"><option value="" disabled>—</option><option v-for="p in active" :key="p.id" :value="p.id">{{ p.name }}</option></select></label>
                            <label>{{ t('Router') }}<select v-model="batch.router_id" required class="block w-full rounded-md border bg-background px-2 py-2"><option v-for="r in routers" :key="r.id" :value="r.id">{{ r.name }}</option></select></label>
                            <label>{{ t('How many') }}<Input v-model="batch.quantity" type="number" min="1" max="500" required /></label>
                            <InputError class="col-span-2" :message="batch.errors.plan_id || batch.errors.quantity" />
                            <Button type="submit" class="col-span-2" :disabled="batch.processing">{{ t('Make codes') }}</Button>
                        </form>
                        <p class="mt-2 text-xs text-muted-foreground">{{ t('A code reaches the router only when it is sold, so an unsold slip is of no use to anyone.') }}</p>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Vouchers') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <form class="flex flex-wrap items-end gap-3" @submit.prevent="apply">
                        <select v-model="filter.status" class="rounded-md border bg-background px-2 py-2"><option value="">{{ t('All') }}</option><option value="unused">{{ t('Unsold') }}</option><option value="sold">{{ t('Sold') }}</option><option value="void">{{ t('Cancelled') }}</option></select>
                        <select v-model="filter.plan" class="rounded-md border bg-background px-2 py-2"><option value="">{{ t('All plans') }}</option><option v-for="p in plans" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                        <Button type="submit" variant="outline">{{ t('Filter') }}</Button>
                    </form>
                    <p v-if="!vouchers.length" class="text-muted-foreground">{{ t('No voucher here.') }}</p>
                    <table v-else class="w-full">
                        <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Code') }}</th><th>{{ t('Plan') }}</th><th>{{ t('Status') }}</th><th class="text-right">{{ t('Price') }}</th><th>{{ t('Sold') }}</th><th /></tr></thead>
                        <tbody>
                            <tr v-for="v in vouchers" :key="v.id" class="border-t">
                                <td class="py-1 font-mono">{{ v.code ?? '••••••••' }}</td><td>{{ v.plan }}</td>
                                <td><Badge :variant="v.status === 'void' ? 'destructive' : v.status === 'sold' ? 'secondary' : 'outline'">{{ t(codeLabel('voucher_' + v.status)) }}</Badge></td>
                                <td class="text-right">{{ v.price_minor === null ? '—' : money(v.price_minor) }}</td><td>{{ v.sold_at ?? '—' }}<span v-if="v.seller"> · {{ v.seller }}</span></td>
                                <td class="text-right"><Button v-if="can.manage && v.status !== 'void'" size="sm" variant="outline" @click="cancel(v)">{{ t('Cancel') }}</Button></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
