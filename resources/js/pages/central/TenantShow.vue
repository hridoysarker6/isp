<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

const props = defineProps<{
    tenant: { id: number; name: string; slug: string; status: string; mode: string };
    subscription: { plan: string; status: string; period_end: string; grace_until: string | null } | null;
    usage: { snap_date: string; staff_users: number; active_customers: number; sms_sent: number; routers: number }[];
    audit: { action: string; result: string; created_at: string; who: string | null }[];
    plans: { id: number; name: string }[];
    can: { impersonate: boolean; billing: boolean };
}>();

const paid = useForm({ until: '' });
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
            <CardContent class="space-y-3">
                <p v-if="subscription" class="text-sm">{{ subscription.plan }} · {{ subscription.status }} · period ends {{ subscription.period_end }}<span v-if="subscription.grace_until"> · grace until {{ subscription.grace_until }}</span></p>
                <p v-else class="text-sm text-muted-foreground">No subscription yet.</p>
                <form v-if="can.billing && subscription" class="flex max-w-sm items-end gap-2" @submit.prevent="paid.post(`/tenants/${tenant.id}/paid`, { preserveScroll: true })">
                    <div class="grid flex-1 gap-1"><Label for="until">Mark paid until</Label><Input id="until" v-model="paid.until" type="date" /></div>
                    <Button :disabled="paid.processing">Save</Button>
                </form>
                <InputError :message="paid.errors.until" />
                <form v-if="can.billing && subscription" class="flex max-w-sm items-end gap-2" @submit.prevent="plan.post(`/tenants/${tenant.id}/plan`, { preserveScroll: true })">
                    <div class="grid flex-1 gap-1"><Label for="plan">Change plan</Label><select id="plan" v-model="plan.plan_id" class="h-9 rounded-md border bg-background px-2 text-sm"><option value="" disabled>Pick a plan</option><option v-for="p in plans" :key="p.id" :value="p.id">{{ p.name }}</option></select></div>
                    <Button :disabled="plan.processing || !plan.plan_id">Change</Button>
                </form>
                <InputError :message="plan.errors.plan_id" />
                <div v-if="can.billing && subscription && subscription.status !== 'canceled'"><Button variant="outline" size="sm" :disabled="cancel.processing" @click="confirmCancel">Cancel subscription</Button></div>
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
