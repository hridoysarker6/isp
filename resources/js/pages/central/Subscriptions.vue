<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

interface Row { id: number; name: string; plan: string; price_minor: number; billing_period: string; status: string; period_end: string; grace_until: string | null; days_left: number }
interface Payment { id: number; tenant_id: number; tenant: string; amount_minor: number; method: string; reference: string | null; period_end: string; created_at: string; who: string | null }
defineProps<{ filter: string | null; counts: Record<string, number>; rows: Row[]; received: { month_minor: number; recent: Payment[] } }>();

const statuses = ['trialing', 'active', 'past_due', 'readonly', 'canceled'];
const label = (s: string) => s.replace('_', ' ');
const taka = (minor: number) => '৳' + (minor / 100).toLocaleString('en-US', { maximumFractionDigits: 2 });
const tone = (s: string) => (s === 'active' ? 'default' : s === 'past_due' || s === 'readonly' ? 'destructive' : 'secondary');
const left = (r: Row) => (r.days_left < 0 ? `${-r.days_left} days over` : r.days_left === 0 ? 'today' : `${r.days_left} days`);
</script>

<template>
    <Head title="Subscriptions" />
    <CentralLayout>
        <div class="flex flex-wrap items-center gap-2 text-sm">
            <Link href="/subscriptions" class="rounded-md border px-3 py-1" :class="filter === null ? 'bg-primary text-primary-foreground' : 'hover:bg-muted'">All</Link>
            <Link v-for="s in statuses" :key="s" :href="`/subscriptions?status=${s}`" class="rounded-md border px-3 py-1 capitalize" :class="filter === s ? 'bg-primary text-primary-foreground' : 'hover:bg-muted'">{{ label(s) }} · {{ counts[s] ?? 0 }}</Link>
            <span class="ml-auto text-muted-foreground">Received this month: <span class="font-medium text-foreground">{{ taka(received.month_minor) }}</span></span>
        </div>

        <Card>
            <CardHeader><CardTitle class="text-base">Subscriptions <span v-if="filter" class="font-normal capitalize text-muted-foreground">· {{ label(filter) }}</span></CardTitle></CardHeader>
            <CardContent>
                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground"><tr><th class="py-1">ISP</th><th>Plan</th><th>Status</th><th>Paid until</th><th>Time left</th></tr></thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.id" class="border-t">
                            <td class="py-1.5"><Link :href="`/tenants/${r.id}`" class="font-medium underline-offset-2 hover:underline">{{ r.name }}</Link></td>
                            <td>{{ r.plan }} <span class="text-muted-foreground">{{ taka(r.price_minor) }}/{{ r.billing_period === 'yearly' ? 'yr' : 'mo' }}</span></td>
                            <td><Badge :variant="tone(r.status)" class="capitalize">{{ label(r.status) }}</Badge></td>
                            <td>{{ r.period_end }}<span v-if="r.grace_until" class="text-xs text-muted-foreground"> · grace to {{ r.grace_until }}</span></td>
                            <td :class="r.days_left < 0 ? 'text-destructive' : r.days_left <= 7 ? 'text-amber-600' : 'text-muted-foreground'">{{ left(r) }}</td>
                        </tr>
                        <tr v-if="!rows.length"><td colspan="5" class="py-3 text-muted-foreground">Nothing here.</td></tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>

        <Card>
            <CardHeader><CardTitle class="flex items-center justify-between text-base">Latest payments <Link href="/payments" class="text-sm font-normal text-primary underline-offset-2 hover:underline">All payments & receipts</Link></CardTitle></CardHeader>
            <CardContent>
                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground"><tr><th class="py-1">When</th><th>ISP</th><th>Amount</th><th>How</th><th>Paid until</th><th>Recorded by</th></tr></thead>
                    <tbody>
                        <tr v-for="p in received.recent" :key="p.id" class="border-t">
                            <td class="py-1.5">{{ p.created_at }}</td>
                            <td><Link :href="`/tenants/${p.tenant_id}`" class="underline-offset-2 hover:underline">{{ p.tenant }}</Link></td>
                            <td>{{ taka(p.amount_minor) }}</td>
                            <td class="capitalize">{{ p.method }}<span v-if="p.reference" class="text-muted-foreground"> · {{ p.reference }}</span></td>
                            <td>{{ p.period_end }}</td>
                            <td class="text-muted-foreground">{{ p.who ?? '—' }}</td>
                        </tr>
                        <tr v-if="!received.recent.length"><td colspan="6" class="py-3 text-muted-foreground">No payment has been recorded yet.</td></tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>
    </CentralLayout>
</template>
