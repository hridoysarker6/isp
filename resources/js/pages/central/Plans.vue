<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

interface Plan {
    id: number;
    code: string;
    name: string;
    price_minor: number;
    billing_period: string;
    included_customers: number;
    extra_customer_price_minor: number;
    limits: Record<string, number>;
    is_active: boolean;
    subscribers: number;
}
defineProps<{ plans: Plan[] }>();

const taka = (minor: number) => '৳' + (minor / 100).toLocaleString('en-US', { maximumFractionDigits: 2 });
const editing = ref<number | null>(null);

// Prices are typed in taka and sent in poisha, so nobody has to count zeros.
const form = useForm({ code: '', name: '', price: '', billing_period: 'monthly', included_customers: 0, extra: '', staff: '', routers: '', sms: '', is_active: true as boolean });
const fill = (p: Plan | null) => {
    editing.value = p?.id ?? null;
    form.defaults({
        code: p?.code ?? '', name: p?.name ?? '', price: p ? String(p.price_minor / 100) : '', billing_period: p?.billing_period ?? 'monthly',
        included_customers: p?.included_customers ?? 0, extra: p ? String(p.extra_customer_price_minor / 100) : '',
        staff: p?.limits.staff != null ? String(p.limits.staff) : '', routers: p?.limits.routers != null ? String(p.limits.routers) : '', sms: p?.limits.sms != null ? String(p.limits.sms) : '', is_active: p?.is_active ?? true,
    }).reset();
    form.clearErrors();
};
const submit = () => {
    form.transform((d) => ({
        code: d.code, name: d.name, price_minor: Math.round(Number(d.price || 0) * 100), billing_period: d.billing_period, included_customers: d.included_customers,
        extra_customer_price_minor: Math.round(Number(d.extra || 0) * 100), limits: { staff: d.staff, routers: d.routers, sms: d.sms }, is_active: d.is_active,
    }));
    const done = { preserveScroll: true, onSuccess: () => { fill(null); } };
    if (editing.value) form.put(`/plans/${editing.value}`, done);
    else form.post('/plans', done);
};
</script>

<template>
    <Head title="Plans" />
    <CentralLayout>
        <Card>
            <CardHeader><CardTitle class="text-base">Plans</CardTitle></CardHeader>
            <CardContent>
                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground"><tr><th class="py-1">Plan</th><th>Price</th><th>Customers included</th><th>Extra customer</th><th>Limits</th><th>ISPs</th><th></th></tr></thead>
                    <tbody>
                        <tr v-for="p in plans" :key="p.id" class="border-t">
                            <td class="py-1.5"><span class="font-medium">{{ p.name }}</span> <span class="text-muted-foreground">{{ p.code }}</span> <Badge v-if="!p.is_active" variant="secondary">off</Badge></td>
                            <td>{{ taka(p.price_minor) }} / {{ p.billing_period === 'yearly' ? 'year' : 'month' }}</td>
                            <td>{{ p.included_customers }}</td>
                            <td>{{ taka(p.extra_customer_price_minor) }}</td>
                            <td class="text-muted-foreground">{{ Object.entries(p.limits).map(([k, v]) => `${k} ${v}`).join(' · ') || 'no limit' }}</td>
                            <td>{{ p.subscribers }}</td>
                            <td class="text-right"><Button size="sm" variant="outline" @click="fill(p)">Edit</Button></td>
                        </tr>
                        <tr v-if="!plans.length"><td colspan="7" class="py-3 text-muted-foreground">No plans yet. Add the first one below.</td></tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>

        <Card>
            <CardHeader><CardTitle class="text-base">{{ editing ? 'Edit plan' : 'New plan' }}</CardTitle></CardHeader>
            <CardContent>
                <form class="grid max-w-2xl gap-3 md:grid-cols-2" @submit.prevent="submit">
                    <div class="grid gap-1"><Label for="code">Code</Label><Input id="code" v-model="form.code" :disabled="editing !== null" placeholder="starter" /><InputError :message="form.errors.code" /></div>
                    <div class="grid gap-1"><Label for="name">Name</Label><Input id="name" v-model="form.name" /><InputError :message="form.errors.name" /></div>
                    <div class="grid gap-1"><Label for="price">Price (৳)</Label><Input id="price" v-model="form.price" inputmode="decimal" /><InputError :message="(form.errors as Record<string, string>).price_minor" /></div>
                    <div class="grid gap-1"><Label for="period">Billed</Label><select id="period" v-model="form.billing_period" class="h-9 rounded-md border bg-background px-2 text-sm"><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select></div>
                    <div class="grid gap-1"><Label for="inc">Customers included</Label><Input id="inc" v-model.number="form.included_customers" type="number" min="0" /></div>
                    <div class="grid gap-1"><Label for="extra">Each extra customer (৳)</Label><Input id="extra" v-model="form.extra" inputmode="decimal" /></div>
                    <div class="grid gap-1"><Label for="staff">Staff limit</Label><Input id="staff" v-model="form.staff" type="number" min="0" placeholder="no limit" /></div>
                    <div class="grid gap-1"><Label for="routers">Router limit</Label><Input id="routers" v-model="form.routers" type="number" min="0" placeholder="no limit" /></div>
                    <div class="grid gap-1"><Label for="sms">SMS limit</Label><Input id="sms" v-model="form.sms" type="number" min="0" placeholder="no limit" /></div>
                    <label class="flex items-center gap-2 self-end text-sm"><input v-model="form.is_active" type="checkbox" /> On sale (new ISPs can pick it)</label>
                    <div class="flex gap-2 md:col-span-2"><Button :disabled="form.processing">{{ editing ? 'Save changes' : 'Add plan' }}</Button><Button v-if="editing" type="button" variant="outline" @click="fill(null)">Cancel</Button></div>
                </form>
            </CardContent>
        </Card>
    </CentralLayout>
</template>
