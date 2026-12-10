<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { watch } from 'vue';

const props = defineProps<{
    tenant: { id: number; name: string; slug: string; status: string; mode: string; suspended_at: string | null; suspended_reason: string | null; terminated_reason: string | null };
    subscription: { plan: string; price_minor: number; billing_period: string; status: string; period_end: string; grace_until: string | null } | null;
    payments: { id: number; amount_minor: number; method: string; reference: string | null; period_start: string; period_end: string; note: string | null; created_at: string; plan: string; who: string | null }[];
    usage: { snap_date: string; staff_users: number; active_customers: number; sms_sent: number; routers: number }[];
    retention: { eligible_on: string; due: boolean; purged_at: string | null } | null;
    meters: { key: string; label: string; used: number; limit: number; pct: number; level: string }[];
    audit: { action: string; result: string; created_at: string; who: string | null }[];
    plans: { id: number; name: string }[];
    can: { impersonate: boolean; billing: boolean; manage: boolean };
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
const page = usePage();
const lifeError = () => (page.props.errors as Record<string, string>).lifecycle;
const flash = () => page.props.flash as string | null;
const susp = useForm({ reason: '' });
const suspend = () => { if (window.confirm('Suspend this ISP? Its staff and public pages stop working until you open it again. Data is kept.')) susp.post(`/tenants/${props.tenant.id}/suspend`, { preserveScroll: true, onSuccess: () => susp.reset() }); };
const resume = useForm({});
const reopen = () => resume.post(`/tenants/${props.tenant.id}/resume`, { preserveScroll: true });
const term = useForm({ reason: '', confirm_slug: '' });
const terminate = () => { if (window.confirm('Close this account for good? The ISP address stops answering and the subscription ends.')) term.post(`/tenants/${props.tenant.id}/terminate`, { preserveScroll: true }); };
const purge = useForm({ confirm_slug: '' });
const purgeNow = () => { if (window.confirm('Delete this ISP\'s data for good? This cannot be undone.')) purge.post(`/tenants/${props.tenant.id}/purge`, { preserveScroll: true }); };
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

        <p v-if="flash()" class="rounded-md border p-3 text-sm">{{ flash() }}</p>
        <InputError :message="lifeError()" />
        <Card v-if="can.manage && tenant.status !== 'terminated' && tenant.status !== 'provisioning'" :class="tenant.status === 'suspended' ? 'border-destructive' : ''">
            <CardHeader><CardTitle class="text-base">{{ tenant.status === 'suspended' ? 'Suspended' : 'Suspend or close this ISP' }}</CardTitle></CardHeader>
            <CardContent class="space-y-4 text-sm">
                <template v-if="tenant.status !== 'suspended'">
                    <form class="flex max-w-xl items-end gap-2" @submit.prevent="suspend">
                        <div class="grid flex-1 gap-1"><Label for="sreason">Reason</Label><Input id="sreason" v-model="susp.reason" placeholder="Unpaid for 60 days, abuse, owner asked…" /><InputError :message="susp.errors.reason" /></div>
                        <Button variant="destructive" :disabled="susp.processing || !susp.reason">Suspend</Button>
                    </form>
                    <p class="text-xs text-muted-foreground">Their staff, customer pages and API stop answering at once. Nothing is deleted and their customers' lines are not touched. Payments and the nightly sweep never open a suspended ISP by themselves.</p>
                </template>
                <template v-else>
                    <p>Since {{ tenant.suspended_at }}: {{ tenant.suspended_reason }}</p>
                    <Button variant="outline" :disabled="resume.processing" @click="reopen">Open again</Button>
                    <form class="grid max-w-xl gap-3 border-t pt-4" @submit.prevent="terminate">
                        <p class="font-medium text-destructive">Close the account</p>
                        <div class="grid gap-1"><Label for="treason">Reason</Label><Input id="treason" v-model="term.reason" /><InputError :message="term.errors.reason" /></div>
                        <div class="grid gap-1"><Label for="tslug">Type <b>{{ tenant.slug }}</b> to confirm</Label><Input id="tslug" v-model="term.confirm_slug" autocomplete="off" /></div>
                        <div><Button variant="destructive" :disabled="term.processing || !term.reason || term.confirm_slug !== tenant.slug">Close account</Button></div>
                    </form>
                </template>
            </CardContent>
        </Card>
        <p v-if="tenant.status === 'terminated'" class="text-sm text-destructive">Account closed: {{ tenant.terminated_reason }}</p>
        <Card v-if="retention" :class="retention.due ? 'border-destructive' : ''">
            <CardHeader><CardTitle class="text-base">Data retention</CardTitle></CardHeader>
            <CardContent class="space-y-3 text-sm">
                <p v-if="retention.purged_at">The data was deleted for good on {{ retention.purged_at }} (UTC). Our payment records and audit log are kept.</p>
                <p v-else-if="!retention.due">The data is kept until <b>{{ retention.eligible_on }}</b>. Until then it cannot be deleted.</p>
                <form v-else-if="can.manage" class="grid max-w-xl gap-3" @submit.prevent="purgeNow">
                    <p class="font-medium text-destructive">The retention period is over. Deleting removes the ISP's whole database, files and keys. It cannot be undone and there is no backup of it left afterwards.</p>
                    <div class="grid gap-1"><Label for="pslug">Type <b>{{ tenant.slug }}</b> to confirm</Label><Input id="pslug" v-model="purge.confirm_slug" autocomplete="off" /></div>
                    <div><Button variant="destructive" :disabled="purge.processing || purge.confirm_slug !== tenant.slug">Delete the data for good</Button></div>
                </form>
                <p v-else>The retention period is over. Only the platform owner can delete the data.</p>
            </CardContent>
        </Card>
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
            <CardHeader><CardTitle class="flex items-center justify-between text-base">Payment history <Link :href="`/payments?tenant=${tenant.id}`" class="text-sm font-normal text-primary underline-offset-2 hover:underline">All payments & receipts</Link></CardTitle></CardHeader>
            <CardContent>
                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground"><tr><th class="py-1">Recorded</th><th>Amount</th><th>How</th><th>Covers</th><th>By</th></tr></thead>
                    <tbody>
                        <tr v-for="p in payments" :key="p.id" class="border-t">
                            <td class="py-1.5"><Link :href="`/payments/${p.id}`" class="underline-offset-2 hover:underline">{{ p.created_at }}</Link></td>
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
            <CardContent class="space-y-3">
                <div v-for="m in meters" :key="m.key" class="flex items-center gap-2 text-sm">
                    <span class="w-36">{{ m.label }}</span>
                    <div class="h-3 flex-1 rounded bg-muted"><div class="h-3 rounded" :class="m.level === 'ok' ? 'bg-emerald-600' : m.level === 'warn' ? 'bg-amber-500' : 'bg-destructive'" :style="{ width: Math.min(100, m.pct) + '%' }" /></div>
                    <span class="w-28 text-right">{{ m.used }} / {{ m.limit }}</span>
                    <span class="w-24 text-right" :class="m.level === 'ok' ? 'text-muted-foreground' : m.level === 'warn' ? 'text-amber-600' : 'text-destructive'">{{ m.level === 'over' ? 'extra charge' : m.level === 'full' ? 'at the limit' : m.level === 'warn' ? 'nearly full' : '' }}</span>
                </div>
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
