<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Row { id: number; code: string; name: string; phone: string; area: string | null; status: string; joined_at: string | null }
interface Pop { id: number; name: string }
interface Zone { id: number; name: string; pops: Pop[] }
interface Branch { id: number; name: string; zones: Zone[] }
interface Pkg { id: number; name: string; price_minor: number; type: string }
const props = defineProps<{
    customers: Row[]; next: number | null; filters: { q: string; status: string; zone: number; package: number; card: string }; tree: Branch[]; packages: Pkg[]; summary: Record<string, number>;
}>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Customers'), href: '/customers' }];

const q = ref(props.filters.q);
const status = ref(props.filters.status);
const zoneId = ref(props.filters.zone || '');
const packageId = ref(props.filters.package || '');
const card = ref(props.filters.card);
const allZones = computed(() => props.tree.flatMap((b) => b.zones));
const query = () => ({ q: q.value || undefined, status: status.value || undefined, zone: zoneId.value || undefined, package: packageId.value || undefined, card: card.value || undefined });
const search = () => router.get(route('customers.index'), query(), { preserveState: true, replace: true });
const pick = (c: string) => {
    card.value = card.value === c ? '' : c;
    status.value = '';
    search();
};
const cards = [
    ['total', 'Total', ''], ['active', 'Active', 'active'], ['expired', 'Expired', 'expired'], ['expire_today', 'Expires today', 'expire_today'], ['expire_3', 'Within 3 days', 'expire_3'],
    ['expire_7', 'Within 7 days', 'expire_7'], ['suspended', 'Suspended', 'suspended'], ['new_month', 'New this month', 'new_month'],
];

const open = ref(false);
const form = useForm({
    name: '', phone: '', address: '', area: '', branch_id: '' as number | '', zone_id: '' as number | '', pop_id: '' as number | '',
    package_id: '' as number | '', pppoe_username: '', pppoe_password: '',
});
const zones = computed(() => props.tree.find((b) => b.id === form.branch_id)?.zones ?? []);
const pops = computed(() => zones.value.find((z) => z.id === form.zone_id)?.pops ?? []);
const submit = () => form.post(route('customers.store'));
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';
const tone = (s: string) => (s === 'active' ? 'default' : s === 'blocked' ? 'destructive' : 'secondary');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Customers')" />
        <div class="space-y-6 p-4">
            <p v-if="errors.step_up" class="rounded-md border p-3 text-sm">
                {{ t('Exporting needs a fresh password check. Confirm your password on the Staff page, then try again.') }}
            </p>
            <div class="grid grid-cols-2 gap-2 md:grid-cols-4 xl:grid-cols-8">
                <button v-for="[key, label, value] in cards" :key="key" type="button" class="rounded-lg border p-3 text-left hover:bg-muted/50" :class="card === value && (value !== '' || !card) ? 'border-primary bg-muted/50' : ''" @click="pick(value)">
                    <p class="text-xs text-muted-foreground">{{ t(label) }}</p>
                    <p class="text-xl font-semibold">{{ n(summary[key] ?? 0) }}</p>
                </button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <form class="flex flex-1 flex-wrap gap-2" @submit.prevent="search">
                    <Input v-model="q" class="max-w-sm" :placeholder="t('Name, phone, ID or PPPoE username')" />
                    <select v-model="status" :class="sel" @change="search">
                        <option value="">{{ t('All statuses') }}</option>
                        <option v-for="s in ['new', 'active', 'left', 'blocked']" :key="s" :value="s">{{ t(s) }}</option>
                    </select>
                    <select v-model="zoneId" :class="sel" @change="search"><option value="">{{ t('All areas') }}</option><option v-for="z in allZones" :key="z.id" :value="z.id">{{ z.name }}</option></select>
                    <select v-model="packageId" :class="sel" @change="search"><option value="">{{ t('All packages') }}</option><option v-for="p in packages" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                    <Button type="submit" variant="outline">{{ t('Search') }}</Button>
                </form>
                <a :href="route('customers.export')" class="text-sm underline">{{ t('Export all (CSV)') }}</a>
                <Button @click="open = !open">{{ t('Add customer') }}</Button>
            </div>

            <Card v-if="open">
                <CardHeader><CardTitle class="text-base">{{ t('New customer') }}</CardTitle></CardHeader>
                <CardContent>
                    <InputError :message="errors.permission || errors.user" />
                    <form class="grid gap-4 md:grid-cols-3" @submit.prevent="submit">
                        <div class="grid gap-1"><Label>{{ t('Name') }}</Label><Input v-model="form.name" /><InputError :message="form.errors.name" /></div>
                        <div class="grid gap-1"><Label>{{ t('Phone') }}</Label><Input v-model="form.phone" placeholder="01XXXXXXXXX" /><InputError :message="form.errors.phone" /></div>
                        <div class="grid gap-1"><Label>{{ t('Area') }}</Label><Input v-model="form.area" /></div>
                        <div class="grid gap-1 md:col-span-3"><Label>{{ t('Address') }}</Label><Input v-model="form.address" /></div>
                        <div class="grid gap-1">
                            <Label>{{ t('Branch') }}</Label>
                            <select v-model="form.branch_id" :class="sel" @change="form.zone_id = ''; form.pop_id = ''"><option value="">—</option><option v-for="b in tree" :key="b.id" :value="b.id">{{ b.name }}</option></select>
                        </div>
                        <div class="grid gap-1">
                            <Label>{{ t('Zone') }}</Label>
                            <select v-model="form.zone_id" :class="sel" :disabled="!zones.length" @change="form.pop_id = ''"><option value="">—</option><option v-for="z in zones" :key="z.id" :value="z.id">{{ z.name }}</option></select>
                        </div>
                        <div class="grid gap-1">
                            <Label>POP</Label>
                            <select v-model="form.pop_id" :class="sel" :disabled="!pops.length"><option value="">—</option><option v-for="p in pops" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                        </div>
                        <div class="grid gap-1">
                            <Label>{{ t('Package') }}</Label>
                            <select v-model="form.package_id" :class="sel"><option value="">{{ t('Add later') }}</option><option v-for="p in packages" :key="p.id" :value="p.id">{{ p.name }} — ৳{{ n(p.price_minor / 100) }}</option></select>
                            <InputError :message="form.errors.package_id" />
                        </div>
                        <div class="grid gap-1"><Label>PPPoE {{ t('username') }}</Label><Input v-model="form.pppoe_username" :disabled="!form.package_id" /><InputError :message="form.errors.pppoe_username" /></div>
                        <div class="grid gap-1"><Label>PPPoE {{ t('password') }}</Label><Input v-model="form.pppoe_password" :disabled="!form.package_id" /></div>
                        <div class="md:col-span-3"><Button :disabled="form.processing">{{ t('Create') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="p-0">
                    <p v-if="!customers.length" class="p-4 text-sm text-muted-foreground">{{ t('No customers found.') }}</p>
                    <table v-else class="w-full text-sm">
                        <thead class="border-b text-left text-muted-foreground">
                            <tr><th class="p-3">ID</th><th class="p-3">{{ t('Name') }}</th><th class="p-3">{{ t('Phone') }}</th><th class="p-3">{{ t('Area') }}</th><th class="p-3">{{ t('Status') }}</th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="c in customers" :key="c.id" class="border-b last:border-0 hover:bg-muted/50">
                                <td class="p-3 font-mono"><Link :href="route('customers.show', { customer: c.id })">{{ c.code }}</Link></td>
                                <td class="p-3">{{ c.name }}</td>
                                <td class="p-3">{{ c.phone }}</td>
                                <td class="p-3">{{ c.area }}</td>
                                <td class="p-3"><Badge :variant="tone(c.status)">{{ t(String(c.status)) }}</Badge></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
            <div v-if="next"><Link :href="route('customers.index', { ...query(), after: next })" class="text-sm underline">{{ t('Next') }}</Link></div>
        </div>
    </AppLayout>
</template>
