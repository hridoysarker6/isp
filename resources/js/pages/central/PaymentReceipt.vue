<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps<{
    payment: { number: string; tenant_id: number; tenant: string; plan: string | null; amount_minor: number; method: string; reference: string | null; period_start: string; period_end: string; note: string | null; created_at: string; who: string | null };
    issuer: string;
}>();
const print = () => window.print();
const taka = (minor: number) => '৳' + (minor / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
</script>

<template>
    <Head :title="'Receipt ' + payment.number" />
    <CentralLayout>
        <div class="flex items-center justify-between text-sm print:hidden">
            <Link href="/payments" class="text-muted-foreground hover:underline">← All payments</Link>
            <Button variant="outline" @click="print">Print</Button>
        </div>
        <Card class="mx-auto w-full max-w-xl">
            <CardHeader>
                <CardTitle class="flex items-start justify-between text-lg"><span>Payment receipt</span><span class="text-base font-normal text-muted-foreground">{{ payment.number }}</span></CardTitle>
                <p class="text-sm text-muted-foreground">{{ issuer }}</p>
            </CardHeader>
            <CardContent class="space-y-3 text-sm">
                <dl class="grid grid-cols-[9rem_1fr] gap-y-2">
                    <dt class="text-muted-foreground">Received from</dt><dd class="font-medium">{{ payment.tenant }}</dd>
                    <dt class="text-muted-foreground">Plan</dt><dd>{{ payment.plan ?? '—' }}</dd>
                    <dt class="text-muted-foreground">Covers</dt><dd>{{ payment.period_start }} → {{ payment.period_end }}</dd>
                    <dt class="text-muted-foreground">Method</dt><dd class="capitalize">{{ payment.method }}<span v-if="payment.reference"> · {{ payment.reference }}</span></dd>
                    <dt class="text-muted-foreground">Recorded</dt><dd>{{ payment.created_at }} UTC<span v-if="payment.who"> · {{ payment.who }}</span></dd>
                    <dt v-if="payment.note" class="text-muted-foreground">Note</dt><dd v-if="payment.note">{{ payment.note }}</dd>
                </dl>
                <div class="flex items-center justify-between border-t pt-3 text-base"><span>Amount received</span><span class="text-xl font-semibold">{{ taka(payment.amount_minor) }}</span></div>
            </CardContent>
        </Card>
    </CentralLayout>
</template>
