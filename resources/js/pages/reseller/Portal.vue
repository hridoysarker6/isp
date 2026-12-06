<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import ResellerLayout from '@/layouts/ResellerLayout.vue';
import { useI18n } from '@/lib/i18n';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Conn { id: number; code: string; name: string; pppoe_username: string | null; expires_on: string | null; service_level: string; package: string; price_minor: number; wholesale_minor: number | null; suspended: boolean }
interface Pending { code: string; name: string; phone: string | null; pppoe_username: string | null; package: string }
interface Topup { id: number; amount_minor: number; method: string; trx_id: string | null; status: string; created_at: string }
interface Line { journal_id: number; type: string; at: string; delta_minor: number; balance_minor: number }
const props = defineProps<{
    reseller: { name: string; code: string; status: string; role: string; credit_limit_minor: number; low_balance_minor: number };
    balance_minor: number; spendable_minor: number; rates: { name: string; price_minor: number; wholesale_price_minor: number }[];
    connections: Conn[]; topups: Topup[]; statement: Line[]; pending: Pending[]; packages: { id: number; name: string; price_minor: number }[];
    can: { topup: boolean; recharge: boolean; create_customer: boolean; suspend: boolean };
}>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const money = (m: number) => `${m < 0 ? '−' : ''}৳${n(Math.trunc(Math.abs(m) / 100))}`;
const low = computed(() => props.reseller.low_balance_minor > 0 && props.balance_minor < props.reseller.low_balance_minor);

const search = ref('');
const shown = computed(() => {
    const q = search.value.trim().toLowerCase();

    return q === '' ? props.connections : props.connections.filter((c) => `${c.name} ${c.code} ${c.pppoe_username ?? ''}`.toLowerCase().includes(q));
});
const recharge = (id: number) => router.post(route('reseller.recharge', { connection: id }), {}, { preserveScroll: true });
const topup = useForm({ amount_taka: '', method: 'bkash', trx_id: '', note: '' });
const send = () => topup.post(route('reseller.topup'), { preserveScroll: true, onSuccess: () => topup.reset('amount_taka', 'trx_id', 'note') });
const signup = useForm({ name: '', phone: '', address: '', package_id: props.packages[0]?.id ?? '', pppoe_username: '', pppoe_password: '' });
const addCustomer = () => signup.post(route('reseller.customer'), { preserveScroll: true, onSuccess: () => signup.reset('name', 'phone', 'address', 'pppoe_username', 'pppoe_password') });
const suspend = (c: Conn) => {
    const reason = window.prompt(t('Why is this line being suspended?'));
    if (reason) router.post(route('reseller.suspend', { connection: c.id }), { reason }, { preserveScroll: true });
};
const unsuspend = (c: Conn) => router.post(route('reseller.unsuspend', { connection: c.id }), {}, { preserveScroll: true });
const expired = (d: string | null) => d === null || d < new Date().toISOString().slice(0, 10);
</script>

<template>
    <Head :title="t('Reseller')" />
    <ResellerLayout :title="reseller.name" :subtitle="`${reseller.code} · ${t(reseller.role)}`">
        <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
        <InputError :message="errors.user" />
        <p v-if="reseller.status !== 'active'" class="rounded-md border border-destructive/50 bg-destructive/10 p-3 text-sm">{{ t('This reseller account is suspended. Contact the ISP.') }}</p>

        <div class="grid gap-4 sm:grid-cols-3">
            <Card>
                <CardHeader><CardTitle class="text-sm text-muted-foreground">{{ t('Wallet') }}</CardTitle></CardHeader>
                <CardContent>
                    <p class="font-mono text-3xl font-bold" :class="balance_minor < 0 ? 'text-destructive' : ''">{{ money(balance_minor) }}</p>
                    <p v-if="low" class="mt-1 text-xs text-amber-600">{{ t('Your balance is low. Top up soon.') }}</p>
                </CardContent>
            </Card>
            <Card>
                <CardHeader><CardTitle class="text-sm text-muted-foreground">{{ t('You can still spend') }}</CardTitle></CardHeader>
                <CardContent><p class="font-mono text-3xl font-bold">{{ money(Math.max(spendable_minor, 0)) }}</p><p class="mt-1 text-xs text-muted-foreground">{{ t('Credit limit') }}: {{ money(reseller.credit_limit_minor) }}</p></CardContent>
            </Card>
            <Card>
                <CardHeader><CardTitle class="text-sm text-muted-foreground">{{ t('Customers') }}</CardTitle></CardHeader>
                <CardContent><p class="font-mono text-3xl font-bold">{{ n(connections.length) }}</p><p class="mt-1 text-xs text-muted-foreground">{{ t('recharge-type lines') }}</p></CardContent>
            </Card>
        </div>

        <Card>
            <CardHeader><CardTitle class="text-base">{{ t('Recharge a customer') }}</CardTitle></CardHeader>
            <CardContent class="space-y-3">
                <Input v-model="search" :placeholder="t('Search name, code or username')" />
                <p v-if="!shown.length" class="text-sm text-muted-foreground">{{ t('No customers found.') }}</p>
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-left text-muted-foreground"><tr class="border-b"><th class="py-1">{{ t('Customer') }}</th><th>{{ t('Package') }}</th><th>{{ t('Valid until') }}</th><th class="text-right">{{ t('You pay') }}</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="c in shown" :key="c.id" class="border-b last:border-0">
                                <td class="py-2">{{ c.name }}<Badge v-if="c.suspended" variant="destructive" class="ml-2">{{ t('Suspended') }}</Badge><br /><span class="font-mono text-xs text-muted-foreground">{{ c.code }}<template v-if="c.pppoe_username"> · {{ c.pppoe_username }}</template></span></td>
                                <td>{{ c.package }}<br /><span class="text-xs text-muted-foreground">{{ t('Retail') }} {{ money(c.price_minor) }}</span></td>
                                <td><span :class="expired(c.expires_on) ? 'text-destructive' : ''">{{ c.expires_on ?? '—' }}</span></td>
                                <td class="text-right font-mono">{{ c.wholesale_minor === null ? '—' : money(c.wholesale_minor) }}</td>
                                <td class="space-x-1 text-right"><Button size="sm" :disabled="!can.recharge || c.wholesale_minor === null" @click="recharge(c.id)">{{ t('Recharge') }}</Button>
                                    <template v-if="can.suspend"><Button v-if="c.suspended" size="sm" variant="outline" @click="unsuspend(c)">{{ t('Switch on') }}</Button><Button v-else size="sm" variant="outline" @click="suspend(c)">{{ t('Suspend') }}</Button></template></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </CardContent>
        </Card>

        <Card v-if="can.create_customer">
            <CardHeader><CardTitle class="text-base">{{ t('Sign up a new customer') }}</CardTitle></CardHeader>
            <CardContent class="space-y-3">
                <p class="text-sm text-muted-foreground">{{ t('The line stays pending until the ISP switches it on after the install. Then you can recharge it.') }}</p>
                <form class="grid gap-2 md:grid-cols-3" @submit.prevent="addCustomer">
                    <Input v-model="signup.name" :placeholder="t('Name')" required /><Input v-model="signup.phone" :placeholder="t('Mobile (01XXXXXXXXX)')" required /><Input v-model="signup.address" :placeholder="t('Address')" />
                    <select v-model="signup.package_id" class="rounded-md border bg-background px-2 text-sm"><option v-for="p in packages" :key="p.id" :value="p.id">{{ p.name }} · {{ money(p.price_minor) }}</option></select>
                    <Input v-model="signup.pppoe_username" :placeholder="t('PPPoE username')" required /><Input v-model="signup.pppoe_password" :placeholder="t('PPPoE password (6+)')" required />
                    <Button size="sm" class="md:col-span-3" :disabled="signup.processing || !packages.length">{{ t('Sign up') }}</Button>
                </form>
                <p v-if="!packages.length" class="text-sm text-muted-foreground">{{ t('You have no package rates yet. Ask the ISP to set them.') }}</p>
                <InputError :message="signup.errors.name || signup.errors.phone || signup.errors.pppoe_username || signup.errors.pppoe_password || signup.errors.package_id" />
                <div v-if="pending.length">
                    <p class="mb-1 text-sm font-medium">{{ t('Waiting for the ISP to switch on') }}</p>
                    <ul class="divide-y text-sm"><li v-for="p in pending" :key="p.code" class="py-1">{{ p.name }} <span class="font-mono text-xs text-muted-foreground">{{ p.code }} · {{ p.pppoe_username }} · {{ p.package }}</span></li></ul>
                </div>
            </CardContent>
        </Card>

        <div class="grid gap-6 md:grid-cols-2">
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Add money to the wallet') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <template v-if="can.topup">
                        <p class="text-sm text-muted-foreground">{{ t('Send the money to the ISP first, then tell us here. The wallet is credited after the ISP confirms.') }}</p>
                        <form class="grid gap-2 sm:grid-cols-2" @submit.prevent="send">
                            <Input v-model="topup.amount_taka" inputmode="decimal" :placeholder="t('Amount (৳)')" required />
                            <select v-model="topup.method" class="rounded-md border bg-background px-2 text-sm"><option v-for="m in ['cash', 'bkash', 'nagad', 'rocket', 'bank']" :key="m" :value="m">{{ t(m) }}</option></select>
                            <Input v-model="topup.trx_id" :placeholder="t('Transaction ID')" class="sm:col-span-2" />
                            <Button size="sm" class="sm:col-span-2" :disabled="topup.processing">{{ t('I have paid') }}</Button>
                        </form>
                        <InputError :message="topup.errors.amount_taka || topup.errors.method" />
                    </template>
                    <p v-else class="text-sm text-muted-foreground">{{ t('Only the reseller owner can ask for a top-up.') }}</p>
                    <ul class="divide-y text-sm">
                        <li v-for="u in topups" :key="u.id" class="flex items-center justify-between py-2"><span><span class="font-mono">{{ money(u.amount_minor) }}</span> · {{ t(String(u.method)) }}<span v-if="u.trx_id" class="text-muted-foreground"> · {{ u.trx_id }}</span><br /><span class="text-xs text-muted-foreground">{{ u.created_at }}</span></span><Badge :variant="u.status === 'approved' ? 'secondary' : u.status === 'rejected' ? 'destructive' : 'default'">{{ t(u.status) }}</Badge></li>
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

        <Card v-if="rates.length">
            <CardHeader><CardTitle class="text-base">{{ t('Your rates') }}</CardTitle></CardHeader>
            <CardContent>
                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground"><tr class="border-b"><th class="py-1">{{ t('Package') }}</th><th class="text-right">{{ t('Retail') }}</th><th class="text-right">{{ t('You pay') }}</th><th class="text-right">{{ t('Your margin') }}</th></tr></thead>
                    <tbody><tr v-for="r in rates" :key="r.name" class="border-b last:border-0"><td class="py-1">{{ r.name }}</td><td class="text-right font-mono">{{ money(r.price_minor) }}</td><td class="text-right font-mono">{{ money(r.wholesale_price_minor) }}</td><td class="text-right font-mono">{{ money(r.price_minor - r.wholesale_price_minor) }}</td></tr></tbody>
                </table>
            </CardContent>
        </Card>
    </ResellerLayout>
</template>
