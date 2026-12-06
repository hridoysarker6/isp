<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{
    tenants: { total: number; by_status: Record<string, number> };
    subscriptions: Record<string, number>;
    mrr_minor: number;
    usage: { active_customers: number; total_customers: number; sms_sent: number; routers: number; staff: number };
    trend: { date: string; customers: number; sms: number }[];
    attention: { id: number; name: string; plan: string; status: string; period_end: string }[];
    applications: { pending: number; failed: number; recent: { id: number; isp_name: string; owner_name: string; status: string; created_at: string }[] };
    health: { failed_jobs: number; stale_snapshots: number; tenants_without_subscription: number };
    activity: { action: string; result: string; created_at: string; who: string | null }[];
    can: { plans: boolean; audit: boolean };
}>();

const taka = (minor: number) => '৳' + (minor / 100).toLocaleString('en-US', { maximumFractionDigits: 0 });
const n = (v: number) => v.toLocaleString('en-US');
const sub = (k: string) => props.subscriptions[k] ?? 0;

// customers over the last 30 days as a small bar chart
const bars = computed(() => {
    const max = Math.max(1, ...props.trend.map((t) => t.customers));
    return props.trend.map((t) => ({ ...t, h: Math.max(2, Math.round((t.customers / max) * 100)) }));
});
const trendDelta = computed(() => (props.trend.length > 1 ? props.trend[props.trend.length - 1].customers - props.trend[0].customers : 0));
const attentionTone = (s: string) => (s === 'readonly' ? 'destructive' : s === 'past_due' ? 'destructive' : 'secondary');
const problems = computed(() => props.health.failed_jobs + props.applications.failed + props.health.stale_snapshots + props.health.tenants_without_subscription);
</script>

<template>
    <Head title="Dashboard" />
    <CentralLayout>
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <Card><CardContent class="space-y-1 p-4"><p class="text-xs text-muted-foreground">ISPs</p><p class="text-2xl font-semibold">{{ n(tenants.total) }}</p><p class="text-xs text-muted-foreground">{{ tenants.by_status.active ?? 0 }} active · {{ tenants.by_status.trial ?? 0 }} trial · {{ tenants.by_status.readonly ?? 0 }} read-only</p></CardContent></Card>
            <Card><CardContent class="space-y-1 p-4"><p class="text-xs text-muted-foreground">Monthly recurring revenue</p><p class="text-2xl font-semibold">{{ taka(mrr_minor) }}</p><p class="text-xs text-muted-foreground">{{ sub('active') }} paying subscriptions</p></CardContent></Card>
            <Card><CardContent class="space-y-1 p-4"><p class="text-xs text-muted-foreground">Active customers (all ISPs)</p><p class="text-2xl font-semibold">{{ n(usage.active_customers) }}</p><p class="text-xs text-muted-foreground">of {{ n(usage.total_customers) }} total · {{ n(usage.routers) }} routers</p></CardContent></Card>
            <Card :class="applications.pending ? 'border-primary' : ''"><CardContent class="space-y-1 p-4"><p class="text-xs text-muted-foreground">Applications waiting</p><p class="text-2xl font-semibold">{{ applications.pending }}</p><Link href="/applications" class="text-xs underline-offset-2 hover:underline">Review applications</Link></CardContent></Card>
        </div>

        <div class="grid gap-4 md:grid-cols-3">
            <Card class="md:col-span-2">
                <CardHeader><CardTitle class="text-base">Active customers, last 30 days <span v-if="trend.length > 1" class="ml-2 text-sm font-normal text-muted-foreground">{{ trendDelta >= 0 ? '+' : '' }}{{ n(trendDelta) }}</span></CardTitle></CardHeader>
                <CardContent>
                    <div v-if="bars.length" class="flex h-32 items-end gap-0.5" role="img" aria-label="Active customers per day">
                        <div v-for="b in bars" :key="b.date" class="flex-1 rounded-t bg-primary/70" :style="{ height: b.h + '%' }" :title="`${b.date}: ${n(b.customers)} customers, ${n(b.sms)} SMS`"></div>
                    </div>
                    <p v-else class="text-sm text-muted-foreground">No usage snapshots yet. They are taken every night.</p>
                </CardContent>
            </Card>
            <Card>
                <CardHeader><CardTitle class="text-base">Subscriptions</CardTitle></CardHeader>
                <CardContent class="space-y-1.5 text-sm">
                    <div v-for="s in ['trialing', 'active', 'past_due', 'readonly', 'canceled']" :key="s" class="flex justify-between"><span class="capitalize text-muted-foreground">{{ s.replace('_', ' ') }}</span><span class="font-medium">{{ sub(s) }}</span></div>
                    <div class="flex justify-between border-t pt-1.5"><span class="text-muted-foreground">SMS sent (latest day)</span><span class="font-medium">{{ n(usage.sms_sent) }}</span></div>
                    <div class="flex justify-between"><span class="text-muted-foreground">ISP staff accounts</span><span class="font-medium">{{ n(usage.staff) }}</span></div>
                </CardContent>
            </Card>
        </div>

        <div class="grid gap-4 md:grid-cols-2">
            <Card>
                <CardHeader><CardTitle class="text-base">Needs attention</CardTitle></CardHeader>
                <CardContent>
                    <p v-if="!attention.length" class="text-sm text-muted-foreground">Nobody is overdue or about to expire.</p>
                    <ul v-else class="space-y-1.5 text-sm">
                        <li v-for="a in attention" :key="a.id" class="flex items-center justify-between gap-2">
                            <span><Link :href="`/tenants/${a.id}`" class="font-medium underline-offset-2 hover:underline">{{ a.name }}</Link> <span class="text-muted-foreground">{{ a.plan }}</span></span>
                            <span class="flex items-center gap-2"><span class="text-muted-foreground">{{ a.period_end }}</span><Badge :variant="attentionTone(a.status)">{{ a.status.replace('_', ' ') }}</Badge></span>
                        </li>
                    </ul>
                </CardContent>
            </Card>
            <Card>
                <CardHeader><CardTitle class="text-base">System health <Badge :variant="problems ? 'destructive' : 'secondary'" class="ml-2">{{ problems ? problems + ' to look at' : 'all clear' }}</Badge></CardTitle></CardHeader>
                <CardContent class="space-y-1.5 text-sm">
                    <div class="flex justify-between"><span class="text-muted-foreground">Failed background jobs</span><span :class="health.failed_jobs ? 'font-medium text-destructive' : ''">{{ health.failed_jobs }}</span></div>
                    <div class="flex justify-between"><span class="text-muted-foreground">ISP setups that failed</span><span :class="applications.failed ? 'font-medium text-destructive' : ''">{{ applications.failed }}</span></div>
                    <div class="flex justify-between"><span class="text-muted-foreground">ISPs without last night's usage snapshot</span><span :class="health.stale_snapshots ? 'font-medium text-destructive' : ''">{{ health.stale_snapshots }}</span></div>
                    <div class="flex justify-between"><span class="text-muted-foreground">ISPs without a subscription</span><span :class="health.tenants_without_subscription ? 'font-medium text-destructive' : ''">{{ health.tenants_without_subscription }}</span></div>
                </CardContent>
            </Card>
        </div>

        <div class="grid gap-4 md:grid-cols-2">
            <Card>
                <CardHeader><CardTitle class="text-base">Latest applications</CardTitle></CardHeader>
                <CardContent>
                    <p v-if="!applications.recent.length" class="text-sm text-muted-foreground">None yet.</p>
                    <ul v-else class="space-y-1.5 text-sm">
                        <li v-for="a in applications.recent" :key="a.id" class="flex items-center justify-between gap-2">
                            <span><Link :href="`/applications/${a.id}`" class="font-medium underline-offset-2 hover:underline">{{ a.isp_name }}</Link> <span class="text-muted-foreground">{{ a.owner_name }}</span></span>
                            <Badge variant="secondary">{{ a.status.replace('_', ' ') }}</Badge>
                        </li>
                    </ul>
                </CardContent>
            </Card>
            <Card>
                <CardHeader><CardTitle class="text-base">Recent staff activity <Link v-if="can.audit" href="/audit" class="ml-2 text-sm font-normal underline-offset-2 hover:underline">All</Link></CardTitle></CardHeader>
                <CardContent>
                    <p v-if="!activity.length" class="text-sm text-muted-foreground">Nothing yet.</p>
                    <ul v-else class="space-y-1 text-sm">
                        <li v-for="(a, i) in activity" :key="i"><span class="text-muted-foreground">{{ a.created_at }}</span> · {{ a.who ?? '—' }} · {{ a.action }}<span v-if="a.result !== 'allowed'" class="text-destructive"> · {{ a.result }}</span></li>
                    </ul>
                </CardContent>
            </Card>
        </div>
    </CentralLayout>
</template>
