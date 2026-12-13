<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Row { id: number; number: string; tenant_id: number; tenant: string; plan: string | null; amount_minor: number; method: string; reference: string | null; period_start: string; period_end: string; note: string | null; created_at: string; who: string | null }
const props = defineProps<{
    filters: { tenant: number; from: string; to: string; method: string }; rows: Row[]; totals: { count: number; amount_minor: number };
    tenants: { id: number; name: string }[]; methods: string[];
}>();

const taka = (minor: number) => '৳' + (minor / 100).toLocaleString('en-US', { maximumFractionDigits: 2 });
const filter = useForm({ tenant: props.filters.tenant || '', method: props.filters.method, from: props.filters.from, to: props.filters.to });
const apply = () => router.get('/payments', { ...filter.data() }, { preserveScroll: true, preserveState: true });
const csvUrl = computed(() => '/payments.csv?' + new URLSearchParams({ tenant: String(props.filters.tenant || ''), method: props.filters.method, from: props.filters.from, to: props.filters.to }).toString());
</script>

<template>
    <Head title="ISP payments" />
    <CentralLayout>
        <Card>
            <CardHeader>
                <CardTitle class="text-base">ISP payments</CardTitle>
                <p class="text-sm text-muted-foreground">Every subscription payment recorded, newest first. Times are UTC. {{ totals.count }} in total, worth {{ taka(totals.amount_minor) }}; at most the latest 300 are listed.</p>
            </CardHeader>
            <CardContent class="space-y-3 text-sm">
                <form class="flex flex-wrap items-end gap-2" @submit.prevent="apply">
                    <select v-model="filter.tenant" class="rounded-md border bg-background px-2 py-2"><option value="">All ISPs</option><option v-for="t in tenants" :key="t.id" :value="t.id">{{ t.name }}</option></select>
                    <select v-model="filter.method" class="rounded-md border bg-background px-2 py-2 capitalize"><option value="">Any method</option><option v-for="m in methods" :key="m" :value="m">{{ m }}</option></select>
                    <Input v-model="filter.from" type="date" class="w-40" /><Input v-model="filter.to" type="date" class="w-40" />
                    <Button type="submit" variant="outline">Show</Button>
                    <a :href="csvUrl" class="text-primary underline">CSV</a>
                </form>
                <table class="w-full">
                    <thead class="text-left text-muted-foreground"><tr><th class="py-1">Receipt</th><th>Recorded</th><th>ISP</th><th>Amount</th><th>How</th><th>Covers</th><th>By</th></tr></thead>
                    <tbody>
                        <tr v-for="p in rows" :key="p.id" class="border-t align-top">
                            <td class="py-1.5"><Link :href="`/payments/${p.id}`" class="font-medium underline-offset-2 hover:underline">{{ p.number }}</Link></td>
                            <td>{{ p.created_at }}</td>
                            <td><Link :href="`/tenants/${p.tenant_id}`" class="underline-offset-2 hover:underline">{{ p.tenant }}</Link><span v-if="p.plan" class="block text-xs text-muted-foreground">{{ p.plan }}</span></td>
                            <td>{{ taka(p.amount_minor) }}</td>
                            <td class="capitalize">{{ p.method }}<span v-if="p.reference" class="text-muted-foreground"> · {{ p.reference }}</span></td>
                            <td>{{ p.period_start }} → {{ p.period_end }}</td>
                            <td class="text-muted-foreground">{{ p.who ?? '—' }}</td>
                        </tr>
                        <tr v-if="!rows.length"><td colspan="7" class="py-3 text-muted-foreground">No payment matches.</td></tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>
    </CentralLayout>
</template>
