<script setup lang="ts">
import BarChart, { type Chart } from '@/components/charts/BarChart.vue';
import StatTile from '@/components/StatTile.vue';
import WelcomeHero from '@/components/WelcomeHero.vue';
import { Badge } from '@/components/ui/badge';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import type { BreadcrumbItem, SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowRight,
    Ban,
    CalendarClock,
    CircleCheck,
    ClipboardCheck,
    Contact,
    FileWarning,
    Hourglass,
    Inbox,
    LifeBuoy,
    Plus,
    Receipt,
    Router,
    ShieldCheck,
    TrendingUp,
    Users,
    Wallet,
    Activity,
    type LucideIcon,
} from 'lucide-vue-next';
import { computed } from 'vue';

interface Glance {
    customers: { active: number; new_month: number; left_month: number; expired: number; expire_7: number; limited: number } | null;
    money: { today: number; today_count: number; month: number; last_month: number; by_method: { label: string; value: number }[]; daily: Chart } | null;
    dues: { outstanding: number; overdue_invoices: number } | null;
    tickets: { open: number; assigned: number; opened_today: number } | null;
    recent_payments: { customer: string; amount: number; method: string; at: string }[];
}

const props = defineProps<{
    overview: { money: Chart | null; growth: Chart | null; tickets: Chart | null };
    glance: Glance;
    network: { up: number; down: number; total: number } | null;
    unmatched: number | null;
    stats: { staff: number; roles: number; events24h: number; pendingApprovals: number };
    recent: { action: string; result: string; at: string | null }[];
}>();

const { t, n, dateTime } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [{ title: t('Dashboard'), href: '/dashboard' }]);
const page = usePage<SharedData>();
const firstName = computed(() => page.props.auth.user.name.split(' ')[0]);
const can = (p: string) => page.props.permissions.includes(p);
const ispName = computed(() => page.props.branding?.display_name || page.props.tenant?.name || '');

// dashboard money is whole taka with lakh grouping (docs/05 §৩.৬)
const taka = (minor: number) => `৳${n(Math.round(minor / 100).toLocaleString('en-IN'))}`;
const count = (v: number) => n(v.toLocaleString('en-IN'));

const g = computed(() => props.glance);
const monthTrend = computed(() => {
    const m = g.value.money;
    if (!m || m.last_month <= 0) return null;
    return Math.round(((m.month - m.last_month) * 100) / m.last_month);
});

const kpis = computed(() => {
    const out: { label: string; value: string; icon: LucideIcon; tone: 'primary' | 'success' | 'warning' | 'info' | 'danger'; hint?: string; href?: string; trend?: number | null; trendLabel?: string }[] = [];
    const m = g.value.money;
    if (m) {
        out.push({ label: t('Collected today'), value: taka(m.today), icon: Wallet, tone: 'success', hint: t(':count payments', { count: count(m.today_count) }), href: can('payments.view') ? '/admin/payments' : undefined });
        out.push({ label: t('Collected this month'), value: taka(m.month), icon: TrendingUp, tone: 'primary', trend: monthTrend.value, trendLabel: monthTrend.value === null ? undefined : t('vs same days last month'), href: can('reports.financial') ? '/admin/reports' : undefined });
    }
    const c = g.value.customers;
    if (c) {
        out.push({ label: t('Active customers'), value: count(c.active), icon: Users, tone: 'info', hint: t(':new new, :left left this month', { new: count(c.new_month), left: count(c.left_month) }), href: '/customers?card=active' });
    }
    const d = g.value.dues;
    if (d) {
        out.push({ label: t('Total dues'), value: taka(d.outstanding), icon: Receipt, tone: 'warning', hint: t(':count invoices past due date', { count: count(d.overdue_invoices) }), href: can('invoices.view') ? '/admin/billing' : undefined });
    }
    if (out.length < 4) {
        out.push({ label: t('Active staff'), value: count(props.stats.staff), icon: ShieldCheck, tone: 'primary', hint: t(':count roles', { count: count(props.stats.roles) }) });
    }
    return out;
});

// "what needs a look today": each row says why and opens the list that fixes it
type Tone = 'danger' | 'warning' | 'info' | 'success';
const attention = computed(() => {
    const rows: { label: string; value: number; icon: LucideIcon; tone: Tone; href?: string }[] = [];
    const c = g.value.customers;
    if (c) {
        rows.push({ label: t('Lines expired, still unpaid'), value: c.expired, icon: Ban, tone: 'danger', href: '/customers?card=expired' });
        rows.push({ label: t('Lines expiring in 7 days'), value: c.expire_7, icon: CalendarClock, tone: 'warning', href: '/customers?card=expire_7' });
        rows.push({ label: t('Restricted or disabled lines'), value: c.limited, icon: Hourglass, tone: 'warning', href: can('service.hold.manual') ? '/admin/service' : '/customers?card=suspended' });
    }
    if (g.value.tickets) {
        rows.push({ label: t('Open tickets'), value: g.value.tickets.open + g.value.tickets.assigned, icon: LifeBuoy, tone: 'info', href: '/admin/tickets' });
    }
    rows.push({ label: t('Pending approvals'), value: props.stats.pendingApprovals, icon: ClipboardCheck, tone: 'info', href: '/admin/approvals' });
    if (props.unmatched !== null) {
        rows.push({ label: t('Unmatched payments'), value: props.unmatched, icon: Inbox, tone: 'warning', href: '/admin/unmatched' });
    }
    if (props.network && props.network.total > 0) {
        rows.push({ label: t('Routers down'), value: props.network.down, icon: Router, tone: 'danger', href: '/admin/routers' });
    }
    if (g.value.dues) {
        rows.push({ label: t('Invoices past due date'), value: g.value.dues.overdue_invoices, icon: FileWarning, tone: 'warning', href: can('invoices.view') ? '/admin/billing' : undefined });
    }
    return rows;
});
const toneText: Record<Tone, string> = { danger: 'text-destructive bg-danger-soft', warning: 'text-warning bg-warning-soft', info: 'text-info bg-info-soft', success: 'text-success bg-success-soft' };
const allClear = computed(() => attention.value.every((r) => r.value === 0));

const methodTotal = computed(() => (g.value.money?.by_method ?? []).reduce((s, m) => s + m.value, 0));
const methodColour = ['bg-chart-1', 'bg-chart-2', 'bg-chart-3', 'bg-chart-4', 'bg-chart-5'];
const share = (v: number) => (methodTotal.value > 0 ? Math.round((v * 100) / methodTotal.value) : 0);

const quick = computed(() =>
    [
        { label: t('Customers'), href: '/customers', icon: Contact, show: can('customers.view') },
        { label: t('Payments'), href: '/admin/payments', icon: Wallet, show: can('payments.view') },
        { label: t('Tickets'), href: '/admin/tickets', icon: LifeBuoy, show: can('tickets.view') },
        { label: t('Reports'), href: '/admin/analytics', icon: Activity, show: can('reports.operational') },
    ].filter((q) => q.show),
);
const initials = (name: string) =>
    name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w.charAt(0))
        .join('')
        .toUpperCase();
</script>

<template>
    <Head :title="t('Dashboard')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
            <WelcomeHero :name="firstName" :subtitle="ispName">
                <Link
                    v-for="q in quick"
                    :key="q.href"
                    :href="q.href"
                    class="inline-flex h-9 items-center gap-2 rounded-lg bg-white/15 px-3 text-sm font-medium ring-1 ring-white/20 transition hover:bg-white/25"
                >
                    <component :is="q.icon" class="size-4" />{{ q.label }}
                </Link>
                <Link
                    v-if="can('customers.create')"
                    href="/customers?new=1"
                    class="inline-flex h-9 items-center gap-2 rounded-lg bg-white px-3 text-sm font-semibold text-foreground shadow-sm transition hover:bg-white/90"
                >
                    <Plus class="size-4" />{{ t('New customer') }}
                </Link>
            </WelcomeHero>

            <!-- the four numbers an owner looks for first -->
            <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" :aria-label="t('Key figures')">
                <StatTile v-for="k in kpis" :key="k.label" v-bind="k" />
            </section>

            <section class="grid gap-4 lg:grid-cols-3">
                <div class="rounded-xl border bg-card p-5 shadow-sm lg:col-span-2">
                    <div class="mb-3 flex items-center justify-between gap-2">
                        <div>
                            <h2 class="font-semibold">{{ t('Daily collection') }}</h2>
                            <p class="text-xs text-muted-foreground">{{ t('Money received each day, after refunds') }}</p>
                        </div>
                        <Link v-if="can('payments.view')" href="/admin/payments" class="inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline">
                            {{ t('All payments') }}<ArrowRight class="size-3.5" />
                        </Link>
                    </div>
                    <BarChart v-if="glance.money" :chart="glance.money.daily" />
                    <BarChart v-else-if="overview.growth" :chart="overview.growth" />
                    <p v-else class="text-sm text-muted-foreground">{{ t('Nothing in this period.') }}</p>
                </div>

                <div class="flex flex-col rounded-xl border bg-card p-5 shadow-sm">
                    <div class="mb-4 flex items-center justify-between gap-2">
                        <h2 class="font-semibold">{{ t('Needs attention') }}</h2>
                        <Badge v-if="allClear" variant="secondary" class="gap-1 bg-success-soft text-success"><CircleCheck class="size-3" />{{ t('All clear') }}</Badge>
                    </div>
                    <ul class="-mx-2 flex-1 space-y-0.5">
                        <li v-for="r in attention" :key="r.label">
                            <component
                                :is="r.href ? Link : 'div'"
                                :href="r.href"
                                class="flex items-center gap-3 rounded-lg px-2 py-2 text-sm transition"
                                :class="r.href ? 'hover:bg-muted' : ''"
                            >
                                <span class="flex size-8 shrink-0 items-center justify-center rounded-lg" :class="r.value > 0 ? toneText[r.tone] : 'bg-muted text-muted-foreground'">
                                    <component :is="r.icon" class="size-4" />
                                </span>
                                <span class="flex-1" :class="r.value > 0 ? 'font-medium' : 'text-muted-foreground'">{{ r.label }}</span>
                                <span class="min-w-8 rounded-full px-2 py-0.5 text-center text-xs font-semibold tabular-nums" :class="r.value > 0 ? toneText[r.tone] : 'text-muted-foreground'">{{ count(r.value) }}</span>
                            </component>
                        </li>
                    </ul>
                </div>
            </section>

            <section v-if="glance.money || network" class="grid gap-4 lg:grid-cols-3">
                <div v-if="glance.money" class="rounded-xl border bg-card p-5 shadow-sm">
                    <h2 class="font-semibold">{{ t('This month by payment method') }}</h2>
                    <p class="text-xs text-muted-foreground">{{ t('Total') }}: {{ taka(methodTotal) }}</p>
                    <p v-if="glance.money.by_method.length === 0" class="mt-4 text-sm text-muted-foreground">{{ t('Nothing in this period.') }}</p>
                    <template v-else>
                        <div class="mt-4 flex h-2.5 overflow-hidden rounded-full bg-muted">
                            <div v-for="(m, i) in glance.money.by_method" :key="m.label" :class="methodColour[i % 5]" :style="{ width: share(m.value) + '%' }" />
                        </div>
                        <ul class="mt-4 space-y-2.5 text-sm">
                            <li v-for="(m, i) in glance.money.by_method" :key="m.label" class="flex items-center gap-2">
                                <span class="size-2.5 shrink-0 rounded-sm" :class="methodColour[i % 5]" />
                                <span class="flex-1">{{ t(m.label) }}</span>
                                <span class="text-xs text-muted-foreground">{{ n(share(m.value)) }}%</span>
                                <span class="w-24 text-right font-medium tabular-nums">{{ taka(m.value) }}</span>
                            </li>
                        </ul>
                    </template>
                </div>

                <div class="rounded-xl border bg-card p-5 shadow-sm" :class="glance.money ? 'lg:col-span-2' : 'lg:col-span-3'">
                    <div class="mb-3 flex items-center justify-between">
                        <h2 class="font-semibold">{{ t('Recent payments') }}</h2>
                        <span v-if="network && network.total" class="inline-flex items-center gap-1.5 text-xs text-muted-foreground">
                            <Router class="size-3.5" />{{ t('Routers') }}: <span class="font-semibold text-success">{{ count(network.up) }} {{ t('up') }}</span>
                            <span v-if="network.down" class="font-semibold text-destructive">· {{ count(network.down) }} {{ t('down') }}</span>
                        </span>
                    </div>
                    <p v-if="glance.recent_payments.length === 0" class="text-sm text-muted-foreground">{{ t('Nothing recorded yet.') }}</p>
                    <ul v-else class="divide-y">
                        <li v-for="(p, i) in glance.recent_payments" :key="i" class="flex items-center gap-3 py-2.5 text-sm">
                            <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-semibold text-primary">{{ initials(p.customer) }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-medium">{{ p.customer }}</span>
                                <span class="block text-xs text-muted-foreground">{{ dateTime(p.at) }}</span>
                            </span>
                            <Badge variant="secondary" class="font-normal">{{ t(p.method) }}</Badge>
                            <span class="w-24 text-right font-semibold tabular-nums">{{ taka(p.amount) }}</span>
                        </li>
                    </ul>
                </div>
            </section>

            <section v-if="overview.money || overview.growth || overview.tickets" class="grid gap-4 xl:grid-cols-3">
                <template v-for="chart in [overview.money, overview.growth, overview.tickets]">
                    <div v-if="chart" :key="chart.title" class="rounded-xl border bg-card p-5 shadow-sm"><BarChart :chart="chart" /></div>
                </template>
            </section>

            <section class="grid gap-4 lg:grid-cols-3">
                <div class="rounded-xl border bg-card p-5 shadow-sm lg:col-span-2">
                    <div class="mb-3 flex items-center justify-between">
                        <div>
                            <h2 class="font-semibold">{{ t('Recent activity') }}</h2>
                            <p class="text-xs text-muted-foreground">{{ t('Latest entries in the audit log') }}</p>
                        </div>
                        <Link v-if="can('audit.view')" href="/admin/audit" class="inline-flex items-center gap-1 text-sm font-medium text-primary hover:underline">
                            {{ t('Audit log') }}<ArrowRight class="size-3.5" />
                        </Link>
                    </div>
                    <p v-if="recent.length === 0" class="text-sm text-muted-foreground">{{ t('Nothing recorded yet.') }}</p>
                    <ol v-else class="relative space-y-3 border-l pl-5">
                        <li v-for="(r, i) in recent" :key="i" class="relative text-sm">
                            <span class="absolute -left-[25px] top-1.5 size-2.5 rounded-full ring-4 ring-card" :class="r.result === 'allowed' ? 'bg-primary' : 'bg-destructive'" />
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-mono text-xs">{{ r.action }}</span>
                                <span class="flex items-center gap-2">
                                    <Badge v-if="r.result !== 'allowed'" variant="destructive">{{ t(String(r.result)) }}</Badge>
                                    <span class="text-xs text-muted-foreground">{{ dateTime(r.at) }}</span>
                                </span>
                            </div>
                        </li>
                    </ol>
                </div>

                <div class="rounded-xl border bg-card p-5 shadow-sm">
                    <h2 class="font-semibold">{{ t('Team & security') }}</h2>
                    <dl class="mt-4 space-y-3 text-sm">
                        <div class="flex items-center justify-between"><dt class="flex items-center gap-2 text-muted-foreground"><Users class="size-4" />{{ t('Active staff') }}</dt><dd class="font-semibold tabular-nums">{{ count(stats.staff) }}</dd></div>
                        <div class="flex items-center justify-between"><dt class="flex items-center gap-2 text-muted-foreground"><ShieldCheck class="size-4" />{{ t('Roles') }}</dt><dd class="font-semibold tabular-nums">{{ count(stats.roles) }}</dd></div>
                        <div class="flex items-center justify-between"><dt class="flex items-center gap-2 text-muted-foreground"><Activity class="size-4" />{{ t('Audit events (24h)') }}</dt><dd class="font-semibold tabular-nums">{{ count(stats.events24h) }}</dd></div>
                        <div v-if="glance.tickets" class="flex items-center justify-between"><dt class="flex items-center gap-2 text-muted-foreground"><AlertTriangle class="size-4" />{{ t('Tickets opened today') }}</dt><dd class="font-semibold tabular-nums">{{ count(glance.tickets.opened_today) }}</dd></div>
                    </dl>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
