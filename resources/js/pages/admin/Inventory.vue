<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { codeLabel } from '@/lib/labels';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Item { id: number; sku: string; name: string; category: string; unit: string; serial_tracked: boolean; reorder_level: number; store: number | null; carried: number | null; mine: number; low: boolean }
interface Holding { staff: string; item: string; unit: string; quantity: number }
interface Unit { serial: string; status: string; item: string; holder: string | null; customer: string | null; at: string }
interface Move { id: number; at: string; kind: string; item: string; units: number; serial: string | null; staff: string | null; customer: string | null; supplier: string | null; note: string | null }
const props = defineProps<{
    stock: { items: Item[]; low: number; mine_only: boolean }; where: { holdings: Holding[]; units: Unit[] }; history: Move[]; categories: string[]; units: string[];
    staff: { id: number; name: string }[]; filters: { category: string; item: number }; me: number;
}>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Inventory'), href: '/admin/inventory' }];
const mineOnly = computed(() => props.stock.mine_only);

const item = useForm({ sku: '', name: '', category: 'onu', unit: 'pcs', serial_tracked: false, reorder_level: 0 as number | '' });
const saveItem = () => item.post(route('admin.inventory.items'), { preserveScroll: true, onSuccess: () => item.reset('sku', 'name') });

const kinds = computed(() => (mineOnly.value ? ['install', 'return', 'recover', 'damage'] : ['receive', 'issue', 'return', 'install', 'recover', 'damage', 'adjust']));
const act = useForm({
    kind: 'receive', item_id: (props.stock.items[0]?.id ?? '') as number | '', quantity: 1 as number | '', serials: '', staff_id: '' as number | '', customer_id: '' as number | '', serial: '',
    unit_cost: '' as number | '', supplier: '', counted: 0 as number | '', lost: false, reason: '', note: '',
});
const chosen = computed(() => props.stock.items.find((i) => i.id === act.item_id));
const submit = () => {
    const k = act.kind;
    const route_ = { receive: 'admin.inventory.receive', issue: 'admin.inventory.issue', return: 'admin.inventory.return', install: 'admin.inventory.install', recover: 'admin.inventory.recover', damage: 'admin.inventory.damage', adjust: 'admin.inventory.adjust' }[k]!;
    act.transform((d) => {
        const base: Record<string, unknown> = { item_id: d.item_id, note: d.note || null };
        if (k === 'adjust') return { item_id: d.item_id, counted: d.counted, reason: d.reason };
        if (k === 'recover') return { ...base, serial: d.serial, staff_id: d.staff_id || null };
        if (!chosen.value?.serial_tracked) base.quantity = d.quantity; else base.serials = d.serials;
        if (k === 'receive') Object.assign(base, { unit_cost: d.unit_cost || null, supplier: d.supplier || null });
        if (k === 'issue') base.staff_id = d.staff_id;
        if (k === 'return' || k === 'install' || k === 'damage') base.staff_id = d.staff_id || null;
        if (k === 'install') base.customer_id = d.customer_id;
        if (k === 'damage') Object.assign(base, { lost: d.lost, reason: d.reason });
        return base;
    }).post(route(route_), { preserveScroll: true, onSuccess: () => act.reset('serials', 'serial', 'note', 'reason', 'quantity') });
};
const filter = useForm({ category: props.filters.category });
const apply = () => router.get(route('admin.inventory'), { ...filter.data() }, { preserveScroll: true, preserveState: true });
const showItem = (id: number) => router.get(route('admin.inventory'), { item: id }, { preserveScroll: true, preserveState: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Inventory')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />
            <Card v-if="stock.low > 0" class="border-amber-500"><CardContent class="p-3 text-sm">{{ t('Running low') }}: {{ n(stock.low) }}</CardContent></Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Record a stock movement') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="submit">
                        <label class="space-y-1"><span>{{ t('What happened') }}</span>
                            <select v-model="act.kind" class="w-full rounded-md border bg-background px-2 py-2"><option v-for="k in kinds" :key="k" :value="k">{{ t(codeLabel('inv_' + k)) }}</option></select></label>
                        <label class="space-y-1"><span>{{ t('Item') }}</span>
                            <select v-model="act.item_id" required class="w-full rounded-md border bg-background px-2 py-2"><option v-for="i in stock.items" :key="i.id" :value="i.id">{{ i.name }}</option></select></label>
                        <template v-if="act.kind === 'adjust'">
                            <label class="space-y-1"><span>{{ t('Counted on the shelf') }}</span><Input v-model="act.counted" type="number" min="0" required /></label>
                        </template>
                        <template v-else-if="act.kind === 'recover'">
                            <label class="space-y-1"><span>{{ t('Serial number') }}</span><Input v-model="act.serial" maxlength="64" required /></label>
                        </template>
                        <template v-else>
                            <label v-if="chosen?.serial_tracked" class="space-y-1 sm:col-span-2"><span>{{ t('Serial numbers (one per line)') }}</span><textarea v-model="act.serials" rows="3" class="w-full rounded-md border bg-background px-2 py-2" /></label>
                            <label v-else class="space-y-1"><span>{{ t('Quantity') }}</span><Input v-model="act.quantity" type="number" min="1" required /></label>
                        </template>
                        <label v-if="['issue'].includes(act.kind)" class="space-y-1"><span>{{ t('Give to') }}</span>
                            <select v-model="act.staff_id" required class="w-full rounded-md border bg-background px-2 py-2"><option v-for="s in staff" :key="s.id" :value="s.id">{{ s.name }}</option></select></label>
                        <label v-if="!mineOnly && ['return', 'install', 'damage', 'recover'].includes(act.kind)" class="space-y-1"><span>{{ act.kind === 'install' || act.kind === 'damage' ? t('From whose stock (empty = store)') : t('Staff member') }}</span>
                            <select v-model="act.staff_id" class="w-full rounded-md border bg-background px-2 py-2"><option value="">—</option><option v-for="s in staff" :key="s.id" :value="s.id">{{ s.name }}</option></select></label>
                        <label v-if="act.kind === 'install'" class="space-y-1"><span>{{ t('Customer ID') }}</span><Input v-model="act.customer_id" type="number" min="1" required /></label>
                        <template v-if="act.kind === 'receive'">
                            <label class="space-y-1"><span>{{ t('Price per unit') }} (৳)</span><Input v-model="act.unit_cost" type="number" step="0.01" min="0" /></label>
                            <label class="space-y-1"><span>{{ t('Supplier') }}</span><Input v-model="act.supplier" maxlength="120" /></label>
                        </template>
                        <template v-if="act.kind === 'damage'">
                            <label class="flex items-center gap-2 pt-6"><input v-model="act.lost" type="checkbox" /> {{ t('Lost (not just broken)') }}</label>
                        </template>
                        <label v-if="['damage', 'adjust'].includes(act.kind)" class="space-y-1 sm:col-span-2"><span>{{ t('Reason') }}</span><Input v-model="act.reason" maxlength="255" required /></label>
                        <label v-else class="space-y-1 sm:col-span-2"><span>{{ t('Note') }}</span><Input v-model="act.note" maxlength="255" /></label>
                        <div class="flex items-end"><Button type="submit" :disabled="act.processing || !stock.items.length">{{ t('Save') }}</Button></div>
                    </form>
                    <InputError :message="errors.item_id" />
                </CardContent>
            </Card>

            <Card v-if="!mineOnly">
                <CardHeader><CardTitle class="text-base">{{ t('Add a new item to the catalogue') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="saveItem">
                        <label class="space-y-1"><span>{{ t('Code') }}</span><Input v-model="item.sku" maxlength="40" required /><InputError :message="errors.sku" /></label>
                        <label class="space-y-1 sm:col-span-2"><span>{{ t('Name') }}</span><Input v-model="item.name" maxlength="120" required /></label>
                        <label class="space-y-1"><span>{{ t('Category') }}</span>
                            <select v-model="item.category" class="w-full rounded-md border bg-background px-2 py-2"><option v-for="c in categories" :key="c" :value="c">{{ t(codeLabel('inv_cat_' + c)) }}</option></select></label>
                        <label class="space-y-1"><span>{{ t('Unit') }}</span>
                            <select v-model="item.unit" class="w-full rounded-md border bg-background px-2 py-2"><option v-for="u in units" :key="u" :value="u">{{ u }}</option></select></label>
                        <label class="space-y-1"><span>{{ t('Warn when store has this many or fewer') }}</span><Input v-model="item.reorder_level" type="number" min="0" /></label>
                        <label class="flex items-center gap-2 pt-6"><input v-model="item.serial_tracked" type="checkbox" /> {{ t('Track every unit by serial number') }}</label>
                        <div class="flex items-end"><Button type="submit" :disabled="item.processing">{{ t('Add item') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ mineOnly ? t('What I carry') : t('Stock') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <form v-if="!mineOnly" class="flex flex-wrap items-end gap-2" @submit.prevent="apply">
                        <select v-model="filter.category" class="rounded-md border bg-background px-2 py-2"><option value="">{{ t('All categories') }}</option><option v-for="c in categories" :key="c" :value="c">{{ t(codeLabel('inv_cat_' + c)) }}</option></select>
                        <Button type="submit" variant="outline">{{ t('Show') }}</Button>
                    </form>
                    <p v-if="!stock.items.length" class="text-muted-foreground">{{ t('Nothing here yet.') }}</p>
                    <table v-else class="w-full">
                        <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Item') }}</th><th>{{ t('Category') }}</th><th v-if="!mineOnly" class="text-right">{{ t('In store') }}</th><th v-if="!mineOnly" class="text-right">{{ t('With staff') }}</th><th class="text-right">{{ t('I carry') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="i in stock.items" :key="i.id" class="cursor-pointer border-t" @click="showItem(i.id)">
                                <td class="py-1">{{ i.name }} <span class="text-xs text-muted-foreground">{{ i.sku }}</span> <Badge v-if="i.low" variant="destructive">{{ t('Low') }}</Badge></td>
                                <td>{{ t(codeLabel('inv_cat_' + i.category)) }}</td>
                                <td v-if="!mineOnly" class="text-right">{{ n(i.store ?? 0) }} {{ i.unit }}</td><td v-if="!mineOnly" class="text-right">{{ n(i.carried ?? 0) }}</td><td class="text-right">{{ n(i.mine) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card v-if="where.holdings.length || where.units.length">
                <CardHeader><CardTitle class="text-base">{{ t('Where is it?') }}</CardTitle></CardHeader>
                <CardContent class="space-y-4 text-sm">
                    <table v-if="where.holdings.length" class="w-full">
                        <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Staff member') }}</th><th>{{ t('Item') }}</th><th class="text-right">{{ t('Quantity') }}</th></tr></thead>
                        <tbody><tr v-for="h in where.holdings" :key="h.staff + h.item" class="border-t"><td class="py-1">{{ h.staff }}</td><td>{{ h.item }}</td><td class="text-right">{{ n(h.quantity) }} {{ h.unit }}</td></tr></tbody>
                    </table>
                    <table v-if="where.units.length" class="w-full">
                        <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Serial number') }}</th><th>{{ t('Item') }}</th><th>{{ t('Status') }}</th><th>{{ t('Where') }}</th></tr></thead>
                        <tbody><tr v-for="u in where.units" :key="u.serial" class="border-t"><td class="py-1 font-mono">{{ u.serial }}</td><td>{{ u.item }}</td><td>{{ t(codeLabel('inv_st_' + u.status)) }}</td><td>{{ u.customer ?? u.holder ?? '—' }}</td></tr></tbody>
                    </table>
                </CardContent>
            </Card>

            <Card v-if="history.length">
                <CardHeader><CardTitle class="text-base">{{ t('Recent movements') }}</CardTitle></CardHeader>
                <CardContent class="text-sm">
                    <table class="w-full">
                        <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('When') }}</th><th>{{ t('What happened') }}</th><th>{{ t('Item') }}</th><th>{{ t('Who / where') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="m in history" :key="m.id" class="border-t align-top">
                                <td class="py-1 whitespace-nowrap">{{ m.at }}</td><td>{{ t(codeLabel('inv_' + m.kind)) }}</td>
                                <td>{{ m.item }} × {{ n(m.units) }}<span v-if="m.serial" class="font-mono text-xs"> {{ m.serial }}</span></td>
                                <td>{{ [m.staff, m.customer, m.supplier].filter(Boolean).join(' · ') || '—' }}<div v-if="m.note" class="text-xs text-muted-foreground">{{ m.note }}</div></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
