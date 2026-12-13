<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Reseller { id: number; code: string; name: string; status: string; phone: string | null; email: string | null; address: string | null; credit_limit_minor: number; low_balance_minor: number; note: string | null; can_create_customer: boolean; can_suspend: boolean }
interface Rate { package_id: number; name: string; price_minor: number; wholesale_price_minor: number }
interface Conn { id: number; code: string; name: string; pppoe_username: string | null; expires_on: string | null; service_level: string; package: string; price_minor: number; wholesale_minor: number | null }
interface Topup { id: number; amount_minor: number; method: string; trx_id: string | null; status: string; source: string; money_account_id: number | null; requested_by: number; note: string | null; created_at: string }
interface Login { id: number; name: string; email: string | null; phone: string | null; status: string; role: string }
interface Line { journal_id: number; type: string; memo: string | null; at: string; delta_minor: number; balance_minor: number }
const props = defineProps<{
    reseller: Reseller; balance_minor: number; rates: Rate[]; packages: { id: number; name: string; price_minor: number }[]; connections: Conn[];
    topups: Topup[]; logins: Login[]; statement: Line[]; money_accounts: { id: number; code: string; name: string }[];
}>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Resellers'), href: '/admin/resellers' }, { title: props.reseller.name, href: '#' }];
const money = (m: number) => `${m < 0 ? '−' : ''}৳${n(Math.trunc(Math.abs(m) / 100))}`;
const plain = (m: number) => String(Math.trunc(m / 100));

const settings = useForm({ name: props.reseller.name, phone: props.reseller.phone ?? '', email: props.reseller.email ?? '', address: props.reseller.address ?? '', note: props.reseller.note ?? '',
    credit_limit_taka: plain(props.reseller.credit_limit_minor), low_balance_taka: plain(props.reseller.low_balance_minor),
    can_create_customer: props.reseller.can_create_customer, can_suspend: props.reseller.can_suspend });
const save = () => settings.patch(route('admin.resellers.update', { reseller: props.reseller.id }), { preserveScroll: true });
const toggle = () => router.patch(route('admin.resellers.update', { reseller: props.reseller.id }), { ...settings.data(), status: props.reseller.status === 'active' ? 'suspended' : 'active' }, { preserveScroll: true });

const rate = useForm({ package_id: '', wholesale_taka: '' });
const addRate = () => rate.post(route('admin.resellers.rate', { reseller: props.reseller.id }), { preserveScroll: true, onSuccess: () => rate.reset() });
const dropRate = (id: number) => router.delete(route('admin.resellers.rate.remove', { reseller: props.reseller.id, package: id }), { preserveScroll: true });

const assign = useForm({ codes: '' });
const doAssign = () => assign.post(route('admin.resellers.assign', { reseller: props.reseller.id }), { preserveScroll: true, onSuccess: () => assign.reset() });

const topup = useForm({ amount_taka: '', method: 'bkash', trx_id: '', money_account_id: props.money_accounts[0]?.id ?? '', note: '' });
const doTopup = () => topup.post(route('admin.resellers.topup', { reseller: props.reseller.id }), { preserveScroll: true, onSuccess: () => topup.reset('amount_taka', 'trx_id', 'note') });
const receivedIn = ref<number | string>(props.money_accounts[0]?.id ?? '');
const decide = (name: string, id: number) => router.post(route(name, { topup: id }), { money_account_id: receivedIn.value }, { preserveScroll: true });

const login = useForm({ name: '', phone: '', email: '', role: 'owner', password: '' });
const addLogin = () => login.post(route('admin.resellers.login.add', { reseller: props.reseller.id }), { preserveScroll: true, onSuccess: () => login.reset() });
const setLogin = (id: number, active: boolean) => router.patch(route('admin.resellers.login.active', { reseller: props.reseller.id, user: id }), { active }, { preserveScroll: true });
const resetLogin = (id: number) => {
    const password = window.prompt(t('New temporary password (at least 8 characters)'));
    if (password) router.post(route('admin.resellers.login.reset', { reseller: props.reseller.id, user: id }), { password }, { preserveScroll: true });
};
const recharge = (id: number) => router.post(route('admin.resellers.recharge', { reseller: props.reseller.id, connection: id }), {}, { preserveScroll: true });
const low = computed(() => props.reseller.low_balance_minor > 0 && props.balance_minor < props.reseller.low_balance_minor);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="reseller.name" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />

            <div class="grid gap-4 md:grid-cols-3">
                <Card>
                    <CardHeader><CardTitle class="text-sm text-muted-foreground">{{ t('Wallet') }}</CardTitle></CardHeader>
                    <CardContent>
                        <p class="font-mono text-3xl font-bold" :class="balance_minor < 0 ? 'text-destructive' : ''">{{ money(balance_minor) }}</p>
                        <p v-if="low" class="mt-1 text-xs text-amber-600">{{ t('Below the low-balance warning') }} ({{ money(reseller.low_balance_minor) }})</p>
                        <p class="mt-1 text-xs text-muted-foreground">{{ t('Credit limit') }}: {{ money(reseller.credit_limit_minor) }}</p>
                    </CardContent>
                </Card>
                <Card class="md:col-span-2">
                    <CardHeader><CardTitle class="flex items-center gap-2 text-base">{{ reseller.name }} <span class="font-mono text-xs text-muted-foreground">{{ reseller.code }}</span><Badge :variant="reseller.status === 'active' ? 'secondary' : 'destructive'">{{ t(reseller.status) }}</Badge></CardTitle></CardHeader>
                    <CardContent>
                        <form class="grid gap-2 md:grid-cols-4" @submit.prevent="save">
                            <Input v-model="settings.name" :placeholder="t('Name')" class="md:col-span-2" /><Input v-model="settings.phone" :placeholder="t('Phone')" /><Input v-model="settings.email" :placeholder="t('Email')" />
                            <Input v-model="settings.credit_limit_taka" inputmode="decimal" :placeholder="t('Credit limit (৳)')" /><Input v-model="settings.low_balance_taka" inputmode="decimal" :placeholder="t('Warn below (৳)')" />
                            <label class="flex items-center gap-2 text-sm md:col-span-2"><input v-model="settings.can_create_customer" type="checkbox" />{{ t('May sign up new customers') }}</label>
                            <label class="flex items-center gap-2 text-sm md:col-span-2"><input v-model="settings.can_suspend" type="checkbox" />{{ t('May suspend its own customers') }}</label>
                            <Button size="sm">{{ t('Save') }}</Button><Button type="button" size="sm" variant="outline" @click="toggle">{{ reseller.status === 'active' ? t('Suspend') : t('Reactivate') }}</Button>
                        </form>
                        <InputError :message="settings.errors.name || settings.errors.credit_limit_taka" />
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Wholesale rates') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <p class="text-sm text-muted-foreground">{{ t('What this reseller pays the ISP per month for each package. A package without a rate cannot be recharged by the reseller.') }}</p>
                    <table v-if="rates.length" class="w-full text-sm">
                        <thead class="text-left text-muted-foreground"><tr class="border-b"><th class="py-1">{{ t('Package') }}</th><th class="text-right">{{ t('Retail') }}</th><th class="text-right">{{ t('Wholesale') }}</th><th class="text-right">{{ t('Margin') }}</th><th></th></tr></thead>
                        <tbody><tr v-for="r in rates" :key="r.package_id" class="border-b last:border-0"><td class="py-1">{{ r.name }}</td><td class="text-right font-mono">{{ money(r.price_minor) }}</td><td class="text-right font-mono">{{ money(r.wholesale_price_minor) }}</td><td class="text-right font-mono">{{ money(r.price_minor - r.wholesale_price_minor) }}</td><td class="text-right"><Button size="sm" variant="ghost" @click="dropRate(r.package_id)">{{ t('Remove') }}</Button></td></tr></tbody>
                    </table>
                    <form class="flex flex-wrap gap-2" @submit.prevent="addRate">
                        <select v-model="rate.package_id" class="rounded-md border bg-background px-2 text-sm" required><option value="" disabled>{{ t('Package') }}</option><option v-for="p in packages" :key="p.id" :value="p.id">{{ p.name }} ({{ money(p.price_minor) }})</option></select>
                        <Input v-model="rate.wholesale_taka" inputmode="decimal" class="w-40" :placeholder="t('Wholesale (৳)')" required /><Button size="sm">{{ t('Set rate') }}</Button>
                    </form>
                    <InputError :message="rate.errors.wholesale_taka || rate.errors.package_id" />
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Customers and recharge') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <form class="flex flex-wrap gap-2" @submit.prevent="doAssign">
                        <Input v-model="assign.codes" class="w-96" :placeholder="t('Customer codes, separated by space or comma')" /><Button size="sm" variant="outline">{{ t('Assign customers') }}</Button>
                    </form>
                    <InputError :message="assign.errors.codes" />
                    <p v-if="!connections.length" class="text-sm text-muted-foreground">{{ t('No active recharge-type connections for this reseller.') }}</p>
                    <table v-else class="w-full text-sm">
                        <thead class="text-left text-muted-foreground"><tr class="border-b"><th class="py-1">{{ t('Customer') }}</th><th>{{ t('Package') }}</th><th>{{ t('Valid until') }}</th><th class="text-right">{{ t('Retail') }}</th><th class="text-right">{{ t('Wholesale') }}</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="c in connections" :key="c.id" class="border-b last:border-0">
                                <td class="py-1">{{ c.name }} <span class="font-mono text-xs text-muted-foreground">{{ c.code }}</span></td><td>{{ c.package }}</td><td>{{ c.expires_on ?? '—' }}</td>
                                <td class="text-right font-mono">{{ money(c.price_minor) }}</td><td class="text-right font-mono">{{ c.wholesale_minor === null ? '—' : money(c.wholesale_minor) }}</td>
                                <td class="text-right"><Button size="sm" :disabled="c.wholesale_minor === null || reseller.status !== 'active'" @click="recharge(c.id)">{{ t('Recharge') }}</Button></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Portal logins') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <p class="text-sm text-muted-foreground">{{ t('The reseller\'s own people sign in at the same address as staff and land on their own screen. They never see anything else of the ISP.') }}</p>
                    <ul class="divide-y text-sm">
                        <li v-for="u in logins" :key="u.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <span>{{ u.name }} <span class="text-muted-foreground">{{ u.phone || u.email }}</span> <Badge variant="secondary">{{ u.role }}</Badge> <Badge v-if="u.status !== 'active'" variant="destructive">{{ t(String(u.status)) }}</Badge></span>
                            <span class="flex gap-1"><Button size="sm" variant="outline" @click="setLogin(u.id, u.status !== 'active')">{{ u.status === 'active' ? t('Disable') : t('Enable') }}</Button><Button size="sm" variant="ghost" @click="resetLogin(u.id)">{{ t('Reset password') }}</Button></span>
                        </li>
                    </ul>
                    <form class="grid gap-2 md:grid-cols-5" @submit.prevent="addLogin">
                        <Input v-model="login.name" :placeholder="t('Name')" required /><Input v-model="login.phone" type="tel" :placeholder="t('Mobile number')" required /><Input v-model="login.email" type="email" :placeholder="t('Email address (optional)')" />
                        <select v-model="login.role" class="rounded-md border bg-background px-2 text-sm"><option value="owner">{{ t('owner') }}</option><option value="staff">{{ t('staff') }}</option></select>
                        <Input v-model="login.password" type="password" autocomplete="new-password" :placeholder="t('Temporary password (8+)')" required /><Button size="sm">{{ t('Add login') }}</Button>
                    </form>
                    <InputError :message="login.errors.phone || login.errors.email || login.errors.password || login.errors.name" />
                </CardContent>
            </Card>
            <div class="grid gap-6 md:grid-cols-2">
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Top-ups') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-3">
                        <form class="grid gap-2 md:grid-cols-3" @submit.prevent="doTopup">
                            <Input v-model="topup.amount_taka" inputmode="decimal" :placeholder="t('Amount (৳)')" required />
                            <select v-model="topup.method" class="rounded-md border bg-background px-2 text-sm"><option v-for="m in ['cash', 'bkash', 'nagad', 'rocket', 'bank', 'card']" :key="m" :value="m">{{ t(m) }}</option></select>
                            <select v-model="topup.money_account_id" class="rounded-md border bg-background px-2 text-sm"><option v-for="a in money_accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select>
                            <Input v-model="topup.trx_id" :placeholder="t('Transaction ID')" class="md:col-span-2" /><Button size="sm">{{ t('Record top-up') }}</Button>
                        </form>
                        <InputError :message="topup.errors.amount_taka || topup.errors.money_account_id" />
                        <label v-if="topups.some((u) => u.status === 'pending')" class="flex items-center gap-2 text-sm">{{ t('Money received in') }}<select v-model="receivedIn" class="rounded-md border bg-background px-2 text-sm"><option v-for="a in money_accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></label>
                        <p v-if="!topups.length" class="text-sm text-muted-foreground">{{ t('No top-ups yet.') }}</p>
                        <ul class="divide-y text-sm">
                            <li v-for="u in topups" :key="u.id" class="flex items-center justify-between gap-2 py-2">
                                <span><span class="font-mono">{{ money(u.amount_minor) }}</span> · {{ t(String(u.method)) }}<span v-if="u.trx_id" class="text-muted-foreground"> · {{ u.trx_id }}</span><span v-if="u.source === 'reseller'" class="ml-1 rounded bg-muted px-1 text-xs">{{ t('asked by the reseller') }}</span><br /><span class="text-xs text-muted-foreground">{{ u.created_at }}</span></span>
                                <span v-if="u.status === 'pending'" class="flex gap-1"><Button size="sm" @click="decide('admin.resellers.topup.approve', u.id)">{{ t('Approve') }}</Button><Button size="sm" variant="outline" @click="decide('admin.resellers.topup.reject', u.id)">{{ t('Reject') }}</Button></span>
                                <Badge v-else :variant="u.status === 'approved' ? 'secondary' : 'destructive'">{{ t(u.status) }}</Badge>
                            </li>
                        </ul>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Wallet statement') }}</CardTitle></CardHeader>
                    <CardContent>
                        <p v-if="!statement.length" class="text-sm text-muted-foreground">{{ t('Nothing yet.') }}</p>
                        <table v-else class="w-full text-sm">
                            <thead class="text-left text-muted-foreground"><tr class="border-b"><th class="py-1">{{ t('When') }}</th><th>{{ t('What') }}</th><th class="text-right">{{ t('Amount') }}</th><th class="text-right">{{ t('Balance') }}</th></tr></thead>
                            <tbody><tr v-for="l in statement" :key="l.journal_id" class="border-b last:border-0"><td class="py-1 text-xs">{{ l.at.slice(0, 16).replace('T', ' ') }}</td><td>{{ t(String(l.type)) }}</td><td class="text-right font-mono" :class="l.delta_minor < 0 ? 'text-destructive' : 'text-green-600'">{{ l.delta_minor < 0 ? '−' : '+' }}{{ money(Math.abs(l.delta_minor)) }}</td><td class="text-right font-mono">{{ money(l.balance_minor) }}</td></tr></tbody>
                        </table>
                    </CardContent>
                </Card>
            </div>
        </div>
    </AppLayout>
</template>
