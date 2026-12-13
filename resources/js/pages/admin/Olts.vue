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

interface Olt { id: number; name: string; vendor: string | null; host: string; port: number; pop: string | null; is_active: boolean; status: string; last_polled_at: string | null; last_error: string | null; weak_dbm: number; onus: number; online: number; offline: number; weak: number }
interface Onu { id: number; olt: string; serial: string; label: string | null; status: string; rx_dbm: number | null; signal: string; last_seen_at: string | null; offline_since: string | null; customer_id: number | null; customer: string | null }
const props = defineProps<{ olts: Olt[]; onus: Onu[]; pops: { id: number; name: string }[]; filters: { filter: string; olt: number; q: string } }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('OLT / ONU'), href: '/admin/olts' }];

const form = useForm({
    name: '', vendor: '', host: '', port: 161 as number | '', community: '', pop_id: '' as number | '', oid_serial: '', oid_status: '', oid_rx: '', oid_name: '',
    online_value: 1 as number | '', rx_divisor: 100 as number | '', weak_dbm: -27 as number | '',
});
const save = () => form.post(route('admin.olts.store'), { preserveScroll: true, onSuccess: () => form.reset('name', 'host', 'community') });
const poll = (id: number) => router.post(route('admin.olts.poll', { olt: id }), {}, { preserveScroll: true });
const toggle = (o: Olt) => router.post(route('admin.olts.active', { olt: o.id }), { active: !o.is_active }, { preserveScroll: true });
const changeKey = (o: Olt) => { const community = prompt(t('New SNMP read community')); if (community) router.post(route('admin.olts.community', { olt: o.id }), { community }, { preserveScroll: true }); };

const filter = useForm({ filter: props.filters.filter, olt: props.filters.olt || '', q: props.filters.q });
const apply = () => router.get(route('admin.olts'), { ...filter.data() }, { preserveScroll: true, preserveState: true });
const tone = (o: Onu) => (o.status === 'offline' ? 'destructive' : o.signal === 'weak' ? 'outline' : 'secondary');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('OLT / ONU')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.olt" />
            <InputError :message="errors.user" />

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('OLTs') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <p v-if="!olts.length" class="text-muted-foreground">{{ t('No OLT added yet.') }}</p>
                    <table v-else class="w-full">
                        <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Name') }}</th><th>{{ t('Last read') }}</th><th class="text-right">ONU</th><th class="text-right">{{ t('Online') }}</th><th class="text-right">{{ t('Offline') }}</th><th class="text-right">{{ t('Weak signal') }}</th><th /></tr></thead>
                        <tbody>
                            <tr v-for="o in olts" :key="o.id" class="border-t align-top">
                                <td class="py-1">{{ o.name }} <Badge :variant="o.status === 'up' ? 'secondary' : o.status === 'down' ? 'destructive' : 'outline'">{{ t(codeLabel('olt_' + o.status)) }}</Badge>
                                    <div class="text-xs text-muted-foreground">{{ o.host }}:{{ o.port }}<span v-if="o.vendor"> · {{ o.vendor }}</span><span v-if="o.pop"> · {{ o.pop }}</span><span v-if="!o.is_active"> · {{ t('stopped') }}</span></div>
                                    <div v-if="o.last_error" class="text-xs text-destructive">{{ o.last_error }}</div></td>
                                <td>{{ o.last_polled_at ?? '—' }}</td>
                                <td class="text-right">{{ n(o.onus) }}</td><td class="text-right">{{ n(o.online) }}</td><td class="text-right">{{ n(o.offline) }}</td><td class="text-right">{{ n(o.weak) }}</td>
                                <td class="space-x-2 whitespace-nowrap text-right">
                                    <Button size="sm" :disabled="!o.is_active" @click="poll(o.id)">{{ t('Read now') }}</Button>
                                    <Button size="sm" variant="outline" @click="changeKey(o)">{{ t('Change community') }}</Button>
                                    <Button size="sm" variant="outline" @click="toggle(o)">{{ o.is_active ? t('Stop') : t('Start') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">ONU</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <form class="flex flex-wrap items-end gap-2" @submit.prevent="apply">
                        <select v-model="filter.olt" class="rounded-md border bg-background px-2 py-2"><option value="">{{ t('All OLTs') }}</option><option v-for="o in olts" :key="o.id" :value="o.id">{{ o.name }}</option></select>
                        <select v-model="filter.filter" class="rounded-md border bg-background px-2 py-2"><option value="all">{{ t('All ONUs') }}</option><option value="offline">{{ t('Offline only') }}</option><option value="weak">{{ t('Weak signal only') }}</option></select>
                        <Input v-model="filter.q" class="w-56" :placeholder="t('Serial, name or customer')" />
                        <Button type="submit" variant="outline">{{ t('Show') }}</Button>
                    </form>
                    <p v-if="!onus.length" class="text-muted-foreground">{{ t('No ONU to show.') }}</p>
                    <table v-else class="w-full">
                        <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Serial number') }}</th><th>OLT</th><th>{{ t('Customer') }}</th><th>{{ t('Status') }}</th><th class="text-right">Rx (dBm)</th><th>{{ t('Seen') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="u in onus" :key="u.id" class="border-t">
                                <td class="py-1 font-mono">{{ u.serial }}<div v-if="u.label" class="font-sans text-xs text-muted-foreground">{{ u.label }}</div></td>
                                <td>{{ u.olt }}</td>
                                <td><a v-if="u.customer_id" :href="'/customers/' + u.customer_id" class="underline">{{ u.customer }}</a><span v-else class="text-muted-foreground">—</span></td>
                                <td><Badge :variant="tone(u)">{{ u.status === 'offline' ? t('Offline') : u.signal === 'weak' ? t('Weak signal') : t('Online') }}</Badge></td>
                                <td class="text-right">{{ u.rx_dbm === null ? '—' : u.rx_dbm.toFixed(2) }}</td>
                                <td>{{ u.status === 'offline' ? (u.offline_since ?? '—') : (u.last_seen_at ?? '—') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Add an OLT') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <p class="text-xs text-muted-foreground">{{ t('The OLT is only read, never changed. Enter the OIDs from your OLT\'s MIB: each one lists one value per ONU.') }}</p>
                    <form class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="save">
                        <label class="space-y-1"><span>{{ t('Name') }}</span><Input v-model="form.name" maxlength="80" required /><InputError :message="errors.name" /></label>
                        <label class="space-y-1"><span>{{ t('Make / model') }}</span><Input v-model="form.vendor" maxlength="40" /></label>
                        <label class="space-y-1"><span>{{ t('IP address') }}</span><Input v-model="form.host" maxlength="64" required /><InputError :message="errors.host" /></label>
                        <label class="space-y-1"><span>SNMP {{ t('port') }}</span><Input v-model="form.port" type="number" min="1" max="65535" /></label>
                        <label class="space-y-1"><span>{{ t('SNMP read community') }}</span><Input v-model="form.community" type="password" autocomplete="off" maxlength="120" required /></label>
                        <label class="space-y-1"><span>POP</span>
                            <select v-model="form.pop_id" class="w-full rounded-md border bg-background px-2 py-2"><option value="">—</option><option v-for="p in pops" :key="p.id" :value="p.id">{{ p.name }}</option></select></label>
                        <label class="space-y-1 sm:col-span-2"><span>OID: {{ t('ONU serial') }}</span><Input v-model="form.oid_serial" placeholder="1.3.6.1.4.1…" required /><InputError :message="errors.oid_serial" /></label>
                        <label class="space-y-1 sm:col-span-2"><span>OID: {{ t('ONU status') }}</span><Input v-model="form.oid_status" required /><InputError :message="errors.oid_status" /></label>
                        <label class="space-y-1 sm:col-span-2"><span>OID: {{ t('Receive power') }}</span><Input v-model="form.oid_rx" required /><InputError :message="errors.oid_rx" /></label>
                        <label class="space-y-1 sm:col-span-2"><span>OID: {{ t('ONU name (optional)') }}</span><Input v-model="form.oid_name" /></label>
                        <label class="space-y-1"><span>{{ t('Status number meaning online') }}</span><Input v-model="form.online_value" type="number" /></label>
                        <label class="space-y-1"><span>{{ t('Power divisor (raw ÷ this = dBm)') }}</span><Input v-model="form.rx_divisor" type="number" min="1" /></label>
                        <label class="space-y-1"><span>{{ t('Weak signal at or below (dBm)') }}</span><Input v-model="form.weak_dbm" type="number" step="0.1" max="0" /></label>
                        <div class="flex items-end"><Button type="submit" :disabled="form.processing">{{ t('Add OLT') }}</Button></div>
                    </form>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
