<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import ServicePanel, { type Service } from '@/components/ServicePanel.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/vue3';

interface Conn {
    id: number; customer: { id: number; code: string; name: string }; type: string; status: string; service_level: string; pppoe_username: string | null;
    has_password: boolean; static_ip: string | null; mac_address: string | null; package: string; price_minor: number; download_kbps: number; upload_kbps: number;
    billing_type: string; billing_cycle: string; billing_day: number | null; next_bill_date: string | null; paid_until: string | null; expires_on: string | null;
    pop: string | null; installation_fee_minor: number; activated_at: string | null; created_at: string;
}
const props = defineProps<{ connection: Conn; service: Service }>();

const { t, n } = useI18n();
const c = props.connection;
const breadcrumbs: BreadcrumbItem[] = [
    { title: t('Customers'), href: '/customers' },
    { title: c.customer.code, href: `/customers/${c.customer.id}` },
    { title: c.pppoe_username ?? `#${c.id}`, href: `/customers/${c.customer.id}/connections/${c.id}` },
];
const mbps = (k: number) => `${n(Math.round(k / 1000))} Mbps`;
const taka = (m: number) => `৳${n(Math.trunc(m / 100))}`;
const setStatus = (status: string) => router.patch(route('customers.connections.status', { customer: c.customer.id, connection: c.id }), { status }, { preserveScroll: true });
const rows: [string, string][] = [
    [t('Package'), `${c.package} — ${taka(c.price_minor)}`], [t('Speed'), `↓ ${mbps(c.download_kbps)} / ↑ ${mbps(c.upload_kbps)}`],
    ['PPPoE', c.pppoe_username ?? '—'], [t('Password'), c.has_password ? '••••••••' : '—'], ['IP', c.static_ip ?? '—'], ['MAC', c.mac_address ?? '—'], ['POP', c.pop ?? '—'],
    [t('Billing'), `${c.billing_type} / ${c.billing_cycle}${c.billing_day ? ` (${c.billing_day})` : ''}`],
    [t('Next bill'), c.next_bill_date ?? '—'], [t('Paid until'), c.paid_until ?? '—'], [t('Expires'), c.expires_on ?? '—'], [t('Installation fee'), taka(c.installation_fee_minor)],
];
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="c.pppoe_username ?? 'Connection'" />
        <div class="space-y-6 p-4">
            <Card>
                <CardHeader>
                    <CardTitle class="flex flex-wrap items-center gap-2 text-lg">
                        {{ c.customer.name }} <span class="font-mono text-sm font-normal text-muted-foreground">{{ c.customer.code }}</span>
                        <Badge>{{ t(String(c.status)) }}</Badge><Badge variant="secondary">{{ c.service_level }}</Badge><Badge variant="secondary">{{ t(String(c.type)) }}</Badge>
                    </CardTitle>
                </CardHeader>
                <CardContent class="space-y-4">
                    <div class="grid gap-2 text-sm md:grid-cols-2">
                        <div v-for="[k, v] in rows" :key="k"><span class="text-muted-foreground">{{ k }}:</span> {{ v }}</div>
                    </div>
                    <div v-if="c.status !== 'terminated'" class="flex flex-wrap gap-2">
                        <Button v-for="s in ['active', 'terminated'].filter((x) => x !== c.status && !(x === 'active' && c.status === 'paused'))" :key="s" size="sm" :variant="s === 'terminated' ? 'destructive' : 'outline'" @click="setStatus(s)">{{ t('Mark as') }} {{ s }}</Button>
                    </div>
                    <p class="text-xs text-muted-foreground">{{ t('To pause or resume a line use the Service box below.') }}</p>
                </CardContent>
            </Card>
            <ServicePanel :service="service" :connection-id="c.id" />
        </div>
    </AppLayout>
</template>
