<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { codeLabel } from '@/lib/labels';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';

interface Problem { id: number; serial: string; label: string | null; status: string; signal: string; rx_dbm: number | null; customer: string | null }
interface Olt { id: number; name: string; status: string; is_active: boolean; onus: number; online: number; offline: number; weak: number; customers_affected: number; problems: Problem[] }
interface Router { id: number; name: string; type: string; status: string }
interface Pop { id: number | null; name: string; customers: number; customers_active: number; routers: Router[]; olts: Olt[] }
defineProps<{ pops: Pop[]; totals: Record<string, number> }>();

const { t, n } = useI18n();
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Network diagram'), href: '/admin/network-diagram' }];
const tone = (s: string) => (s === 'up' ? 'secondary' : s === 'down' ? 'destructive' : 'outline');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Network diagram')" />
        <div class="space-y-6 p-4">
            <div class="grid grid-cols-2 gap-3 text-sm md:grid-cols-4">
                <Card><CardContent class="pt-4"><div class="text-muted-foreground">{{ t('Routers down') }}</div><div class="text-2xl" :class="{ 'text-destructive': totals.routers_down }">{{ n(totals.routers_down) }} / {{ n(totals.routers) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-muted-foreground">{{ t('OLTs not answering') }}</div><div class="text-2xl" :class="{ 'text-destructive': totals.olts_down }">{{ n(totals.olts_down) }} / {{ n(totals.olts) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-muted-foreground">{{ t('Offline ONUs') }}</div><div class="text-2xl" :class="{ 'text-destructive': totals.onus_offline }">{{ n(totals.onus_offline) }} / {{ n(totals.onus) }}</div></CardContent></Card>
                <Card><CardContent class="pt-4"><div class="text-muted-foreground">{{ t('Customers cut off') }}</div><div class="text-2xl" :class="{ 'text-destructive': totals.customers_affected }">{{ n(totals.customers_affected) }}</div></CardContent></Card>
            </div>

            <p v-if="!pops.length" class="text-sm text-muted-foreground">{{ t('Nothing in the network yet. Add POPs, routers and OLTs first.') }}</p>

            <Card v-for="p in pops" :key="p.id ?? 'none'">
                <CardHeader>
                    <CardTitle class="text-base">{{ p.id === null ? t('Not tied to a POP') : p.name }}
                        <span v-if="p.id !== null" class="ml-2 text-sm font-normal text-muted-foreground">{{ n(p.customers_active) }} / {{ n(p.customers) }} {{ t('customers active') }}</span>
                    </CardTitle>
                </CardHeader>
                <CardContent class="space-y-4 text-sm">
                    <div v-if="p.routers.length" class="flex flex-wrap gap-2">
                        <span v-for="r in p.routers" :key="r.id" class="rounded-md border px-2 py-1">{{ r.name }} <span class="text-xs text-muted-foreground">{{ r.type }}</span> <Badge :variant="tone(r.status)">{{ t(codeLabel('olt_' + r.status)) }}</Badge></span>
                    </div>
                    <div v-for="o in p.olts" :key="o.id" class="ml-4 border-l-2 pl-4">
                        <div>{{ o.name }} <Badge :variant="tone(o.status)">{{ t(codeLabel('olt_' + o.status)) }}</Badge>
                            <span class="ml-2 text-muted-foreground">ONU {{ n(o.onus) }} · {{ t('Online') }} {{ n(o.online) }} · {{ t('Offline') }} {{ n(o.offline) }} · {{ t('Weak signal') }} {{ n(o.weak) }}</span>
                            <span v-if="o.customers_affected" class="ml-2 text-destructive">{{ n(o.customers_affected) }} {{ t('customers cut off') }}</span></div>
                        <ul v-if="o.problems.length" class="ml-4 mt-1 space-y-0.5">
                            <li v-for="x in o.problems" :key="x.id" class="flex flex-wrap gap-2">
                                <Badge :variant="x.status === 'offline' ? 'destructive' : 'outline'">{{ x.status === 'offline' ? t('Offline') : t('Weak signal') }}</Badge>
                                <span>{{ x.customer ?? x.label ?? x.serial }}</span><span class="text-muted-foreground">{{ x.serial }}<span v-if="x.rx_dbm !== null"> · {{ x.rx_dbm }} dBm</span></span>
                            </li>
                        </ul>
                    </div>
                    <p v-if="!p.routers.length && !p.olts.length" class="text-muted-foreground">{{ t('No router or OLT here.') }}</p>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
