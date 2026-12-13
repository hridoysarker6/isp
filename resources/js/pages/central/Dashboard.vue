<script setup lang="ts">
import StatTile from '@/components/StatTile.vue';
import WelcomeHero from '@/components/WelcomeHero.vue';
import { Badge } from '@/components/ui/badge';
import CentralLayout from '@/layouts/CentralLayout.vue';
import type { SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { AlertTriangle, ArrowRight, Building2, CircleCheck, CreditCard, Inbox, Package, Users } from 'lucide-vue-next';
import { computed, ref } from 'vue';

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

const page = usePage<SharedData>();
const firstName = computed(() => (page.props.auth.user?.name ?? '').split(' ')[0]);
const taka = (minor: number) => '৳' + Math.round(minor / 100).toLocaleString('en-IN');
const n = (v: number) => v.toLocaleString('en-IN');
const sub = (k: string) => props.subscriptions[k] ?? 0;

// customers over the last 30 days as bars; hovering a bar shows that day
const max = computed(() => Math.max(1, ...props.trend.map((t) => t.customers)));
const min = computed(() => Math.min(...props.trend.map((t) => t.customers)));
const bars = computed(() => props.trend.map((t) => ({ ...t, h: Math.max(3, Math.round((t.customers / max.value) * 100)) })));
const trendDelta = computed(() => (props.trend.length > 1 ? props.trend[props.trend.length - 1].customers - props.trend[0].customers : 0));
const hovered = ref<number | null>(null);
const shown = computed(() => (hovered.value === null ? null : props.trend[hovered.value]));

const tone = (s: string) =>
    s === 'readonly' || s === 'past_due' || s === 'failed' || s === 'rejected'
        ? 'bg-danger-soft text-destructive'
        : s === 'trialing' || s === 'trial' || s === 'pending_review'
          ? 'bg-info-soft text-info'
          : s === 'active' || s === 'provisioned'
            ? 'bg-success-soft text-success'
            : 'bg-muted text-muted-foreground';
const label = (s: string) => s.replace(/_/g, ' ');

const health = computed(() => [
    { label: 'Failed background jobs', value: props.health.failed_jobs },
    { label: 'ISP setups that failed', value: props.applications.failed },
    { label: "ISPs without last night's usage snapshot", value: props.health.stale_snapshots },
    { label: 'ISPs without a subscription', value: props.health.tenants_without_subscription },
]);
const problems = computed(() => health.value.reduce((s, h) => s + h.value, 0));

const subRows = computed(() => {
    const keys = ['active', 'trialing', 'past_due', 'readonly', 'canceled'];
    const total = Math.max(1, keys.reduce((s, k) => s + sub(k), 0));
    return keys.map((k) => ({ key: k, value: sub(k), pct: Math.round((sub(k) * 100) / total) }));
});
const subColour: Record<string, string> = { active: 'bg-success', trialing: 'bg-info', past_due: 'bg-warning', readonly: 'bg-destructive', canceled: 'bg-muted-foreground/40' };
</script>

<template>
    <Head title="Dashboard" />
    <CentralLayout>
        <WelcomeHero :name="firstName" subtitle="Platform overview: every ISP, subscription and background job in one place.">
            <Link href="/applications" class="inline-flex h-9 items-center gap-2 rounded-lg bg-white/15 px-3 text-sm font-medium ring-1 ring-white/20 transition hover:bg-white/25">
                <Inbox class="size-4" />Applications
                <span v-if="applications.pending" class="rounded-full bg-white px-1.5 text-xs font-semibold text-foreground">{{ applications.pending }}</span>
            </Link>
            <Link href="/tenants" class="inline-flex h-9 items-center gap-2 rounded-lg bg-white/15 px-3 text-sm font-medium ring-1 ring-white/20 transition hover:bg-white/25"><Building2 class="size-4" />All ISPs</Link>
            <Link href="/subscriptions" class="inline-flex h-9 items-center gap-2 rounded-lg bg-white/15 px-3 text-sm font-medium ring-1 ring-white/20 transition hover:bg-white/25"><CreditCard class="size-4" />Subscriptions</Link>
            <Link v-if="can.plans" href="/plans" class="inline-flex h-9 items-center gap-2 rounded-lg bg-white/15 px-3 text-sm font-medium ring-1 ring-white/20 transition hover:bg-white/25"><Package class="size-4" />Plans</Link>
        </WelcomeHero>

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Key figures">
            <StatTile
                label="ISPs on the platform"
                :value="n(tenants.total)"
                :icon="Building2"
                tone="primary"
                :hint="`${tenants.by_status.active ?? 0} active · ${tenants.by_status.trial ?? 0} trial · ${tenants.by_status.readonly ?? 0} read-only`"
                href="/tenants"
            />
            <StatTile label="Monthly recurring revenue" :value="taka(mrr_minor)" :icon="CreditCard" tone="success" :hint="`${sub('active')} paying subscriptions`" href="/payments" />
            <StatTile
                label="Active customers (all ISPs)"
                :value="n(usage.active_customers)"
                :icon="Users"
                tone="info"
                :hint="`of ${n(usage.total_customers)} total · ${n(usage.routers)} routers`"
                href="/usage"
            />
            <StatTile
                label="Applications waiting"
                :value="n(applications.pending)"
                :icon="Inbox"
                :tone="applications.pending ? 'warning' : 'primary'"
                :hint="applications.failed ? `${applications.failed} failed setups` : 'Review new ISP sign-ups'"
                href="/applications"
            />
        </section>

        <section class="grid gap-4 lg:grid-cols-3">
            <div class="rounded-xl border bg-card p-5 shadow-sm lg:col-span-2">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <h2 class="font-semibold">Active customers, last 30 days</h2>
                        <p class="text-xs text-muted-foreground">Sum of every ISP's nightly usage snapshot</p>
                    </div>
                    <span
                        v-if="trend.length > 1"
                        class="rounded-full px-2 py-0.5 text-xs font-semibold"
                        :class="trendDelta >= 0 ? 'bg-success-soft text-success' : 'bg-danger-soft text-destructive'"
                        >{{ trendDelta >= 0 ? '+' : '' }}{{ n(trendDelta) }} in 30 days</span
                    >
                </div>
                <template v-if="bars.length">
                    <p class="mt-3 h-5 text-xs" aria-live="polite">
                        <template v-if="shown"><span class="font-medium">{{ shown.date }}</span> · {{ n(shown.customers) }} customers · {{ n(shown.sms) }} SMS</template>
                        <span v-else class="text-muted-foreground">Highest {{ n(max) }} · lowest {{ n(min) }}</span>
                    </p>
                    <div class="mt-2 flex h-44 items-end gap-1 border-b border-dashed" role="img" aria-label="Active customers per day" @mouseleave="hovered = null">
                        <div
                            v-for="(b, i) in bars"
                            :key="b.date"
                            class="flex h-full flex-1 items-end rounded-sm"
                            :class="hovered === i ? 'bg-muted' : ''"
                            @mouseenter="hovered = i"
                        >
                            <div class="w-full rounded-t-sm bg-gradient-to-t from-primary/70 to-primary transition-opacity" :class="hovered !== null && hovered !== i ? 'opacity-50' : ''" :style="{ height: b.h + '%' }" />
                        </div>
                    </div>
                    <div class="mt-1.5 flex justify-between text-[11px] text-muted-foreground">
                        <span>{{ trend[0]?.date }}</span><span>{{ trend[trend.length - 1]?.date }}</span>
                    </div>
                </template>
                <p v-else class="mt-4 text-sm text-muted-foreground">No usage snapshots yet. They are taken every night.</p>
            </div>

            <div class="rounded-xl border bg-card p-5 shadow-sm">
                <h2 class="font-semibold">Subscriptions</h2>
                <div class="mt-4 flex h-2.5 overflow-hidden rounded-full bg-muted">
                    <div v-for="r in subRows" :key="r.key" :class="subColour[r.key]" :style="{ width: r.pct + '%' }" />
                </div>
                <ul class="mt-4 space-y-2.5 text-sm">
                    <li v-for="r in subRows" :key="r.key" class="flex items-center gap-2">
                        <span class="size-2.5 rounded-sm" :class="subColour[r.key]" />
                        <span class="flex-1 capitalize text-muted-foreground">{{ label(r.key) }}</span>
                        <span class="font-semibold tabular-nums">{{ r.value }}</span>
                    </li>
                </ul>
                <dl class="mt-4 space-y-2 border-t pt-4 text-sm">
                    <div class="flex justify-between"><dt class="text-muted-foreground">SMS sent (latest day)</dt><dd class="font-semibold tabular-nums">{{ n(usage.sms_sent) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-muted-foreground">ISP staff accounts</dt><dd class="font-semibold tabular-nums">{{ n(usage.staff) }}</dd></div>
                </dl>
            </div>
        </section>

        <section class="grid gap-4 lg:grid-cols-2">
            <div class="rounded-xl border bg-card p-5 shadow-sm">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="font-semibold">Needs attention</h2>
                    <Link href="/subscriptions" class="inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline">Subscriptions<ArrowRight class="size-3.5" /></Link>
                </div>
                <p v-if="!attention.length" class="flex items-center gap-2 text-sm text-muted-foreground"><CircleCheck class="size-4 text-success" />Nobody is overdue or about to expire.</p>
                <ul v-else class="divide-y">
                    <li v-for="a in attention" :key="a.id" class="flex items-center justify-between gap-3 py-2.5 text-sm">
                        <span class="flex min-w-0 items-center gap-3">
                            <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-xs font-semibold text-primary">{{ a.name.charAt(0) }}</span>
                            <span class="min-w-0">
                                <Link :href="`/tenants/${a.id}`" class="block truncate font-medium hover:underline">{{ a.name }}</Link>
                                <span class="text-xs text-muted-foreground">{{ a.plan }} · ends {{ a.period_end }}</span>
                            </span>
                        </span>
                        <span class="shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold capitalize" :class="tone(a.status)">{{ label(a.status) }}</span>
                    </li>
                </ul>
            </div>

            <div class="rounded-xl border bg-card p-5 shadow-sm">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="font-semibold">System health</h2>
                    <Badge variant="secondary" class="gap-1" :class="problems ? 'bg-danger-soft text-destructive' : 'bg-success-soft text-success'">
                        <component :is="problems ? AlertTriangle : CircleCheck" class="size-3" />{{ problems ? problems + ' to look at' : 'All clear' }}
                    </Badge>
                </div>
                <ul class="space-y-1">
                    <li v-for="h in health" :key="h.label" class="flex items-center gap-3 rounded-lg px-2 py-2 text-sm" :class="h.value ? 'bg-danger-soft/60' : ''">
                        <component :is="h.value ? AlertTriangle : CircleCheck" class="size-4 shrink-0" :class="h.value ? 'text-destructive' : 'text-success'" />
                        <span class="flex-1" :class="h.value ? 'font-medium' : 'text-muted-foreground'">{{ h.label }}</span>
                        <span class="font-semibold tabular-nums" :class="h.value ? 'text-destructive' : 'text-muted-foreground'">{{ h.value }}</span>
                    </li>
                </ul>
            </div>
        </section>

        <section class="grid gap-4 lg:grid-cols-2">
            <div class="rounded-xl border bg-card p-5 shadow-sm">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="font-semibold">Latest applications</h2>
                    <Link href="/applications" class="inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline">All<ArrowRight class="size-3.5" /></Link>
                </div>
                <p v-if="!applications.recent.length" class="text-sm text-muted-foreground">None yet.</p>
                <ul v-else class="divide-y">
                    <li v-for="a in applications.recent" :key="a.id" class="flex items-center justify-between gap-3 py-2.5 text-sm">
                        <span class="min-w-0">
                            <Link :href="`/applications/${a.id}`" class="block truncate font-medium hover:underline">{{ a.isp_name }}</Link>
                            <span class="text-xs text-muted-foreground">{{ a.owner_name }} · {{ a.created_at }}</span>
                        </span>
                        <span class="shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold capitalize" :class="tone(a.status)">{{ label(a.status) }}</span>
                    </li>
                </ul>
            </div>

            <div class="rounded-xl border bg-card p-5 shadow-sm">
                <div class="mb-3 flex items-center justify-between">
                    <h2 class="font-semibold">Recent staff activity</h2>
                    <Link v-if="can.audit" href="/audit" class="inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline">Audit log<ArrowRight class="size-3.5" /></Link>
                </div>
                <p v-if="!activity.length" class="text-sm text-muted-foreground">Nothing yet.</p>
                <ol v-else class="relative space-y-3 border-l pl-5">
                    <li v-for="(a, i) in activity" :key="i" class="relative text-sm">
                        <span class="absolute -left-[25px] top-1.5 size-2.5 rounded-full ring-4 ring-card" :class="a.result === 'allowed' ? 'bg-primary' : 'bg-destructive'" />
                        <p><span class="font-medium">{{ a.who ?? '—' }}</span> <span class="font-mono text-xs text-muted-foreground">{{ a.action }}</span></p>
                        <p class="text-xs text-muted-foreground">
                            {{ a.created_at }}<span v-if="a.result !== 'allowed'" class="text-destructive"> · {{ a.result }}</span>
                        </p>
                    </li>
                </ol>
            </div>
        </section>
    </CentralLayout>
</template>
