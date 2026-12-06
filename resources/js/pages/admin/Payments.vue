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
import { computed, ref } from 'vue';

interface Pay { id: number; receipt_no: string; amount_minor: number; method: string; channel: string; status: string; trx_id: string | null; received_at: string; wallet_minor: number; refunded_minor: number; customer_code: string; customer_name: string; account: string }
interface Account { id: number; code: string; name: string; kind: string; identifier: string | null }
interface Session { id: number; account: string; status: string; opening_minor: number; expected_minor: number | null; counted_minor: number | null; difference_minor: number | null; opened_at: string }
interface Conn { id: number; pppoe_username: string | null; billing_type: string; status: string; expires_on: string | null; package: string }
interface Lookup { customer: { id: number; code: string; name: string; phone: string }; wallet_minor: number; owed_minor: number; connections: Conn[] }
const props = defineProps<{ payments: Pay[]; accounts: Account[]; accountKinds: string[]; sessions: Session[]; mySession: number | null; lookup: Lookup | null }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Payments'), href: '/admin/payments' }];
const taka = (minor: number) => `৳${n((minor / 100).toFixed(2).replace(/\.00$/, ''))}`;
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';

const code = ref(props.lookup?.customer.code ?? '');
const find = () => router.get(route('admin.payments'), { customer: code.value || undefined }, { preserveState: true });

const token = () => Math.random().toString(36).slice(2, 12) + Date.now().toString(36);
const form = useForm({ customer_code: props.lookup?.customer.code ?? '', amount: '', method: 'cash', money_account_id: '' as number | '', trx_id: '', connection_id: '' as number | '', token: token() });
const receive = () => form.post(route('admin.payments.receive'), { preserveScroll: true, onSuccess: () => { form.reset('amount', 'trx_id'); form.token = token(); } });

const reverse = (p: Pay) => { const reason = window.prompt(t('Reason for reversing')); if (reason) router.post(route('admin.payments.reverse', { payment: p.id }), { reason }, { preserveScroll: true }); };
const refund = (p: Pay) => {
    const amount = window.prompt(t('Refund amount in taka (wallet money only)'));
    const reason = amount ? window.prompt(t('Reason')) : null;
    const acc = form.money_account_id || props.accounts[0]?.id;
    if (amount && reason && acc) router.post(route('admin.payments.refund', { payment: p.id }), { amount, reason, money_account_id: acc }, { preserveScroll: true });
};
const recharge = (c: Conn) => router.post(route('admin.connections.recharge', { connection: c.id }), {}, { preserveScroll: true });

const acct = useForm({ code: '', name: '', kind: 'cash_drawer', identifier: '' });
const addAccount = () => acct.post(route('admin.money-accounts.store'), { preserveScroll: true, onSuccess: () => acct.reset() });
const open = useForm({ money_account_id: '' as number | '', opening: '' });
const openSession = () => open.post(route('admin.teller.open'), { preserveScroll: true, onSuccess: () => open.reset() });
const closeSession = (s: Session) => { const counted = window.prompt(t('Cash counted in the drawer (taka)')); if (counted) router.post(route('admin.teller.close', { session: s.id }), { counted }, { preserveScroll: true }); };
const tone = (s: string) => (s === 'completed' ? 'default' : s === 'reversed' ? 'secondary' : 'outline');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Payments')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />
            <p v-if="errors.step_up" class="rounded-md border p-3 text-sm">{{ t('This needs a fresh password check. Confirm your password on the Staff page, then try again.') }}</p>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Take a payment') }}</CardTitle></CardHeader>
                <CardContent class="space-y-4">
                    <form class="flex items-end gap-2" @submit.prevent="find">
                        <div class="grid gap-1"><Label>{{ t('Customer code') }}</Label><Input v-model="code" placeholder="C000001" /></div>
                        <Button variant="outline">{{ t('Find') }}</Button>
                    </form>
                    <div v-if="lookup" class="rounded-md border p-3 text-sm">
                        <div class="font-medium">{{ lookup.customer.name }} <span class="text-muted-foreground">{{ lookup.customer.code }} · {{ lookup.customer.phone }}</span></div>
                        <div class="mt-1">{{ t('Owes') }} {{ taka(lookup.owed_minor) }} · {{ t('Wallet') }} {{ taka(lookup.wallet_minor) }}</div>
                        <div v-for="c in lookup.connections" :key="c.id" class="mt-1 flex items-center gap-2 text-xs">
                            <span class="font-mono">{{ c.pppoe_username }}</span> {{ c.package }} · {{ c.billing_type }}<span v-if="c.expires_on"> · {{ t('valid to') }} {{ c.expires_on }}</span>
                            <Button v-if="c.billing_type === 'recharge' && c.status === 'active'" size="sm" variant="outline" @click="recharge(c)">{{ t('Recharge from wallet') }}</Button>
                        </div>
                    </div>
                    <form class="grid gap-3 md:grid-cols-4" @submit.prevent="receive">
                        <div class="grid gap-1"><Label>{{ t('Customer code') }}</Label><Input v-model="form.customer_code" /></div>
                        <div class="grid gap-1"><Label>{{ t('Amount (taka)') }}</Label><Input v-model="form.amount" inputmode="decimal" /></div>
                        <div class="grid gap-1"><Label>{{ t('Method') }}</Label><select v-model="form.method" :class="sel"><option v-for="m in ['cash', 'bkash', 'nagad', 'rocket', 'bank', 'card']" :key="m" :value="m">{{ t(m) }}</option></select></div>
                        <div class="grid gap-1"><Label>{{ t('Into') }}</Label><select v-model="form.money_account_id" :class="sel"><option value="">—</option><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></div>
                        <div class="grid gap-1"><Label>{{ t('Transaction ID (mobile money)') }}</Label><Input v-model="form.trx_id" /></div>
                        <div class="grid gap-1"><Label>{{ t('For connection') }}</Label>
                            <select v-model="form.connection_id" :class="sel"><option value="">{{ t('Not specified') }}</option><option v-for="c in lookup?.connections ?? []" :key="c.id" :value="c.id">{{ c.pppoe_username }}</option></select>
                        </div>
                        <div class="md:col-span-4"><Button :disabled="form.processing">{{ t('Receive') }}</Button></div>
                    </form>
                    <InputError :message="form.errors.amount || form.errors.customer_code" />
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Counter sessions') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <form v-if="!mySession" class="flex flex-wrap items-end gap-2" @submit.prevent="openSession">
                        <div class="grid gap-1"><Label>{{ t('Drawer') }}</Label><select v-model="open.money_account_id" :class="sel"><option value="">—</option><option v-for="a in accounts.filter((x) => x.kind === 'cash_drawer' || x.kind === 'collector')" :key="a.id" :value="a.id">{{ a.name }}</option></select></div>
                        <div class="grid gap-1"><Label>{{ t('Opening cash (taka)') }}</Label><Input v-model="open.opening" inputmode="decimal" class="w-36" /></div>
                        <Button size="sm">{{ t('Open session') }}</Button>
                    </form>
                    <table v-if="sessions.length" class="w-full text-sm">
                        <tbody>
                            <tr v-for="s in sessions" :key="s.id" class="border-b last:border-0">
                                <td class="p-2">{{ s.account }}</td><td class="p-2 text-xs">{{ s.opened_at }}</td>
                                <td class="p-2"><Badge :variant="s.status === 'open' ? 'default' : 'secondary'">{{ t(String(s.status)) }}</Badge></td>
                                <td class="p-2 text-xs"><span v-if="s.counted_minor !== null">{{ taka(s.expected_minor ?? 0) }} → {{ taka(s.counted_minor) }} ({{ taka(s.difference_minor ?? 0) }})</span></td>
                                <td class="p-2 text-right"><Button v-if="s.status === 'open' && s.id === mySession" size="sm" variant="outline" @click="closeSession(s)">{{ t('Close & count') }}</Button></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Recent payments') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <p v-if="!payments.length" class="p-4 text-sm text-muted-foreground">{{ t('No payments yet.') }}</p>
                    <table v-else class="w-full text-sm">
                        <tbody>
                            <tr v-for="p in payments" :key="p.id" class="border-b last:border-0">
                                <td class="p-3 font-mono text-xs">{{ p.receipt_no }}<div class="text-muted-foreground">{{ p.received_at }}</div></td>
                                <td class="p-3">{{ p.customer_name }}<div class="text-xs text-muted-foreground">{{ p.customer_code }}</div></td>
                                <td class="p-3">{{ taka(p.amount_minor) }}<div v-if="p.wallet_minor" class="text-xs text-muted-foreground">{{ t('to wallet') }} {{ taka(p.wallet_minor) }}</div></td>
                                <td class="p-3 text-xs">{{ t(String(p.method)) }} · {{ t(String(p.channel)) }}<div class="text-muted-foreground">{{ p.account }} {{ p.trx_id }}</div></td>
                                <td class="p-3"><Badge :variant="tone(p.status)">{{ t(String(p.status)) }}</Badge></td>
                                <td class="space-x-1 p-3 text-right">
                                    <Button v-if="p.status === 'completed' && p.wallet_minor > p.refunded_minor" size="sm" variant="ghost" @click="refund(p)">{{ t('Refund') }}</Button>
                                    <Button v-if="p.status === 'completed'" size="sm" variant="ghost" @click="reverse(p)">{{ t('Reverse') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Money accounts') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <ul class="text-sm"><li v-for="a in accounts" :key="a.id" class="py-1">{{ a.name }} <span class="text-xs text-muted-foreground">{{ a.code }} · {{ t(String(a.kind)) }} {{ a.identifier }}</span></li></ul>
                    <form class="grid gap-3 md:grid-cols-5" @submit.prevent="addAccount">
                        <Input v-model="acct.code" :placeholder="t('Code')" /><Input v-model="acct.name" :placeholder="t('Name')" />
                        <select v-model="acct.kind" :class="sel"><option v-for="k in accountKinds" :key="k" :value="k">{{ t(k) }}</option></select>
                        <Input v-model="acct.identifier" :placeholder="t('Number (optional)')" /><Button size="sm">{{ t('Add') }}</Button>
                    </form>
                    <InputError :message="acct.errors.code" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
