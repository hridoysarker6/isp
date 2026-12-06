<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import ResellerLayout from '@/layouts/ResellerLayout.vue';
import { useI18n } from '@/lib/i18n';
import { uuid } from '@/lib/uuid';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

interface Cust { id: number; code: string; name: string; phone: string | null; address: string | null; route: string | null; due_minor: number }
const props = defineProps<{
    name: string; cash_minor: number; cash_limit_minor: number; customers: Cust[];
    today: { receipt_no: string; amount_minor: number; status: string; name: string }[];
    open_settlement: { id: number; submitted_minor: number; submitted_at: string } | null;
}>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const money = (m: number) => `${m < 0 ? '−' : ''}৳${n(Math.trunc(Math.abs(m) / 100))}`;
const full = computed(() => props.cash_limit_minor > 0 && props.cash_minor >= props.cash_limit_minor);

const search = ref('');
const shown = computed(() => {
    const q = search.value.trim().toLowerCase();

    return q === '' ? props.customers : props.customers.filter((c) => `${c.name} ${c.code} ${c.phone ?? ''}`.toLowerCase().includes(q));
});

// One payment keeps its id until it succeeds, so a tap that is sent twice is still one payment.
const amounts = reactive<Record<number, string>>({});
const ids = reactive<Record<number, string>>({});
const take = (c: Cust) => {
    const amount = amounts[c.id] ?? String(Math.trunc(c.due_minor / 100));
    ids[c.id] ??= uuid();
    router.post(route('collector.receive'), { customer_id: c.id, amount_taka: amount, client_uuid: ids[c.id] }, {
        preserveScroll: true,
        onSuccess: () => { delete ids[c.id]; delete amounts[c.id]; },
    });
};

const hand = useForm({ counted_taka: '', note: '' });
const settle = () => hand.post(route('collector.settle'), { preserveScroll: true, onSuccess: () => hand.reset() });
</script>

<template>
    <Head :title="t('Collector')" />
    <ResellerLayout :title="t('Collector')" :subtitle="name">
        <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
        <InputError :message="errors.user" />

        <Card>
            <CardHeader><CardTitle class="text-sm text-muted-foreground">{{ t('Cash you hold') }}</CardTitle></CardHeader>
            <CardContent>
                <p class="font-mono text-3xl font-bold" :class="full ? 'text-destructive' : ''">{{ money(cash_minor) }}</p>
                <p v-if="cash_limit_minor" class="mt-1 text-xs text-muted-foreground">{{ t('Limit') }}: {{ money(cash_limit_minor) }}<template v-if="full"> · {{ t('Hand over before taking more.') }}</template></p>
            </CardContent>
        </Card>

        <Card>
            <CardHeader><CardTitle class="text-base">{{ t('Your customers') }}</CardTitle></CardHeader>
            <CardContent class="space-y-3">
                <Input v-model="search" :placeholder="t('Search name, code or phone')" />
                <p v-if="!shown.length" class="text-sm text-muted-foreground">{{ t('No customers found.') }}</p>
                <ul class="divide-y">
                    <li v-for="c in shown" :key="c.id" class="space-y-2 py-3 text-sm">
                        <div class="flex justify-between gap-2">
                            <span><strong>{{ c.name }}</strong> <span class="font-mono text-xs text-muted-foreground">{{ c.code }}</span><br /><span class="text-xs text-muted-foreground">{{ c.phone }}<template v-if="c.address"> · {{ c.address }}</template><template v-if="c.route"> · {{ c.route }}</template></span></span>
                            <span class="text-right"><span class="text-xs text-muted-foreground">{{ t('Due') }}</span><br /><span class="font-mono font-semibold" :class="c.due_minor > 0 ? 'text-destructive' : ''">{{ money(c.due_minor) }}</span></span>
                        </div>
                        <form class="flex gap-2" @submit.prevent="take(c)">
                            <Input v-model="amounts[c.id]" inputmode="decimal" :placeholder="String(Math.trunc(c.due_minor / 100))" class="w-28" />
                            <Button size="sm" :disabled="full">{{ t('Take cash') }}</Button>
                        </form>
                    </li>
                </ul>
            </CardContent>
        </Card>

        <div class="grid gap-4 sm:grid-cols-2">
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Hand cash to the ISP') }}</CardTitle></CardHeader>
                <CardContent class="space-y-2">
                    <p v-if="open_settlement" class="rounded-md border p-3 text-sm">{{ t('Waiting for the ISP to confirm') }}: <span class="font-mono">{{ money(open_settlement.submitted_minor) }}</span></p>
                    <form v-else class="space-y-2" @submit.prevent="settle">
                        <Input v-model="hand.counted_taka" inputmode="decimal" :placeholder="t('Cash you counted (৳)')" required />
                        <Input v-model="hand.note" :placeholder="t('Note (optional)')" />
                        <Button size="sm" class="w-full" :disabled="hand.processing || cash_minor <= 0">{{ t('I have handed it over') }}</Button>
                    </form>
                </CardContent>
            </Card>
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Taken today') }}</CardTitle></CardHeader>
                <CardContent>
                    <p v-if="!today.length" class="text-sm text-muted-foreground">{{ t('Nothing yet.') }}</p>
                    <ul v-else class="divide-y text-sm"><li v-for="p in today" :key="p.receipt_no" class="flex justify-between py-1.5"><span>{{ p.name }} <span class="font-mono text-xs text-muted-foreground">{{ p.receipt_no }}</span></span><span class="font-mono">{{ money(p.amount_minor) }} <Badge v-if="p.status !== 'completed'" variant="destructive">{{ t(p.status) }}</Badge></span></li></ul>
                </CardContent>
            </Card>
        </div>
    </ResellerLayout>
</template>
