<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { watch } from 'vue';

const props = defineProps<{
    tenant: { id: number; name: string; slug: string; status: string; mode: string };
    subscription: { plan: string; price_minor: number; billing_period: string; status: string; period_end: string; grace_until: string | null } | null;
    payments: { id: number; amount_minor: number; method: string; reference: string | null; period_start: string; period_end: string; note: string | null; created_at: string; plan: string; who: string | null }[];
    usage: { snap_date: string; staff_users: number; active_customers: number; sms_sent: number; routers: number }[];
    audit: { action: string; result: string; created_at: string; who: string | null }[];
    plans: { id: number; name: string }[];
    can: { impersonate: boolean; billing: boolean };
}>();

const taka = (minor: number) => '৳' + (minor / 100).toLocaleString('en-US', { maximumFractionDigits: 2 });
// The amount follows the plan price and the number of periods until someone types their own.
const paid = useForm({ periods: 1, amount: '', method: 'cash', reference: '', note: '' });
const suggest = () => (props.subscription ? String((props.subscription.price_minor * paid.periods) / 100) : '');
paid.amount = suggest();
watch(() => [paid.periods, props.subscription?.price_minor], () => (paid.amount = suggest()));
const pay = () => {
    paid.transform((d) => ({ periods: d.periods, amount_minor: Math.round(Number(d.amount || 0) * 100), method: d.method, reference: d.reference || null, note: d.note || null }));
    paid.post(`/tenants/${props.tenant.id}/paid`, { preserveScroll: true, onSuccess: () => paid.reset('reference', 'note') });
};
const extra = useForm({ days: 7, note: '' });
const grant = () => extra.post(`/tenants/${props.tenant.id}/extend`, { preserveScroll: true, onSuccess: () => extra.reset('note') });
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';
const plan = useForm({ plan_id: '' });
const cancel = useForm({});
const confirmCancel = () => {
    if (window.confirm('Cancel this ISP\'s subscription? Their staff become read-only. End-customer lines are not touched.')) cancel.post(`/tenants/${props.tenant.id}/cancel`, { preserveScroll: true });
};
const enter = useForm({ reason: '', ticket_ref: '', owner_consent: false });
</script>

<template>
    <Head :title="tenant.name" />
    <CentralLayout>
        <Link href="/tenants" class="text-sm text-muted-foreground hover:underline">← All ISPs</Link>
        <div class="flex items-center gap-2">
            <h1 class="text-xl font-semibold">{{ tenant.name }}</h1>
            <Badge variant="secondary">{{ tenant.status }}</Badge>
            <Badge variant="secondary">{{ tenant.mode }}</Badge>
        </div>

        <Card>
            <CardHeader><CardTitle class="text-base">Subscription</CardTitle></CardHeader>
            <CardContent class="space-y-4">
                <p v-if="subscription" class="text-sm">
                    <span class="font-medium">{{ subscription.plan }}</span> · {{ taka(subscription.price_minor) }} / {{ subscription.billing_period === 'yearly' ? 'year' : 'month' }} ·
                    <Badge :variant="subscription.status === 'active' ? 'default' : subscription.status === 'trialing' ? 'secondary' : 'destructive'" class="capitalize">{{ subscription.status.replace('_', ' ') }}</Badge>
                    · paid until {{ subscription.period_end }}<span v-if="subscription.grace_until"> · grace until {{ subscription.grace_until }}</span>
                </p>
                <p v-else class="text-sm text-muted-foreground">No subscription yet.</p>

                <div v-if="can.billing && subscription" class="grid gap-6 md:grid-cols-2">
                    <form class="grid gap-3" @submit.prevent="pay">
                        <p class="text-sm font-medium">Record a payment</p>
                        <div class="grid grid-cols-2 gap-3">
                            <div class="grid gap-1"><Label for="periods">{{ subscription.billing_period === 'yearly' ? 'Years' : 'Months' }}</Label><Input id="periods" v-model.number="paid.periods" type="number" min="1" max="24" /></div>
                            <div class="grid gap-1"><Label for="amount">Amount received (৳)</Label><Input id="amount" v-model="paid.amount" inputmode="decimal" /></div>
                            <div class="grid gap-1"><Label for="method">How</Label><select id="method" v-model="paid.method" :class="sel"><option value="cash">Cash</option><option value="bank">Bank</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="other">Other</option></select></div>
                            <div class="grid gap-1"><Label for="ref">Reference</Label><Input id="ref" v-model="paid.reference" placeholder="Transaction ID" /></div>
                        </div>
                        <div class="grid gap-1"><Label for="pnote">Note</Label><Input id="pnote" v-model="paid.note" /></div>
                        <InputError :message="(paid.errors as Record<string, string>).amount_minor || paid.errors.periods" />
                        <p class="text-xs text-muted-foreground">The new period starts where the paid time ends, so nothing is lost by paying early. An ISP in read-only mode is switched back on.</p>
                        <div><Button :disabled="paid.processing">Save payment</Button></div>
                    </form>

                    <div class="space-y-5">
                        <form class="grid gap-3" @submit.prevent="grant">
                            <p class="text-sm font-medium">Give extra days (no payment)</p>
                            <div class="flex items-end gap-2">
                                <div class="grid w-24 gap-1"><Label for="days">Days</Label><Input id="days" v-model.number="extra.days" type="number" min="1" max="90" /></div>
                                <div class="grid flex-1 gap-1"><Label for="enote">Why</Label><Input id="enote" v-model="extra.note" placeholder="Longer trial, transfer pending…" /></div>
                                <Button variant="outline" :disabled="extra.processing">Add days</Button>
                            </div>
                            <InputError :message="extra.errors.days" />
                        </form>
                        <form class="flex items-end gap-2" @submit.prevent="plan.post(`/tenants/${tenant.id}/plan`, { preserveScroll: true })">
                            <div class="grid flex-1 gap-1"><Label for="plan">Change plan</Label><select id="plan" v-model="plan.plan_id" :class="sel"><option value="" disabled>Pick a plan</option><option v-for="p in plans" :key="p.id" :value="p.id">{{ p.name }}</option></select></div>
                            <Button variant="outline" :disabled="plan.processing || !plan.plan_id">Change</Button>
                        </form>
                        <InputError :message="plan.errors.plan_id" />
                        <div v-if="subscription.status !== 'canceled'"><Button variant="outline" size="sm" :disabled="cancel.processing" @click="confirmCancel">Cancel subscription</Button></div>
                    </div>
                </div>
            </CardContent>
        </Card>

        <Card>
            <CardHeader><CardTitle class="text-base">Payment history</CardTitle></CardHeader>
            <CardContent>
                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground"><tr><th class="py-1">Recorded</th><th>Amount</th><th>How</th><th>Covers</th><th>By</th></tr></thead>
                    <tbody>
                        <tr v-for="p in payments" :key="p.id" class="border-t">
                            <td class="py-1.5">{{ p.created_at }}</td>
                            <td>{{ taka(p.amount_minor) }} <span class="text-muted-foreground">{{ p.plan }}</span></td>
                            <td class="capitalize">{{ p.method }}<span v-if="p.reference" class="text-muted-foreground"> · {{ p.reference }}</span><span v-if="p.note" class="block text-xs text-muted-foreground">{{ p.note }}</span></td>
                            <td>{{ p.period_start }} → {{ p.period_end }}</td>
                            <td class="text-muted-foreground">{{ p.who ?? '—' }}</td>
                        </tr>
                        <tr v-if="!payments.length"><td colspan="5" class="py-3 text-muted-foreground">No payment recorded yet.</td></tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>
        <Card v-if="can.impersonate">
            <CardHeader><CardTitle class="text-base">View as this ISP (read-only, 30 minutes)</CardTitle></CardHeader>
            <CardContent>
                <form class="grid max-w-xl gap-3" @submit.prevent="enter.post(`/tenants/${tenant.id}/impersonate`)">
                    <div class="grid gap-1"><Label for="reason">Reason</Label><Input id="reason" v-model="enter.reason" /><InputError :message="enter.errors.reason" /></div>
                    <div class="grid gap-1"><Label for="ticket">Support ticket</Label><Input id="ticket" v-model="enter.ticket_ref" /></div>
                    <label class="flex items-center gap-2 text-sm"><input v-model="enter.owner_consent" type="checkbox" /> The ISP owner agreed</label>
                    <p class="text-xs text-muted-foreground">The ISP sees this entry in its own audit log. A ticket or the owner's consent is required.</p>
                    <div><Button :disabled="enter.processing">Open ISP</Button></div>
                </form>
            </CardContent>
        </Card>

        <Card>
            <CardHeader><CardTitle class="text-base">Usage (last 7 days)</CardTitle></CardHeader>
            <CardContent>
                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground"><tr><th>Date</th><th>Staff</th><th>Customers</th><th>SMS</th><th>Routers</th></tr></thead>
                    <tbody><tr v-for="u in usage" :key="u.snap_date" class="border-t"><td>{{ u.snap_date }}</td><td>{{ u.staff_users }}</td><td>{{ u.active_customers }}</td><td>{{ u.sms_sent }}</td><td>{{ u.routers }}</td></tr></tbody>
                </table>
            </CardContent>
        </Card>

        <Card>
            <CardHeader><CardTitle class="text-base">Platform activity</CardTitle></CardHeader>
            <CardContent>
                <ul class="space-y-1 text-sm">
                    <li v-for="(a, i) in audit" :key="i">{{ a.created_at }} · {{ a.who ?? '—' }} · {{ a.action }} · {{ a.result }}</li>
                </ul>
            </CardContent>
        </Card>
    </CentralLayout>
</template>
