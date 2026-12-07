<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { useI18n } from '@/lib/i18n';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

interface Hold { reason: string; level: string; since: string; note: string | null; source: string; deferred_until: string | null; expires_at: string | null; counts: boolean }
export interface Service {
    level: string; sync_status: string; actual_level: string | null; status: string; holds: Hold[]; overdue_minor: number; overdue_since: string | null;
    next: { at: string; what: string; after_deferral?: boolean } | null;
    promise: { id: number; promised_until: string; note: string | null } | null;
    exemption: { id: number; reason: string; expires_on: string; mode: string } | null;
    timeline: { type: string; from: string | null; to: string | null; reason: string | null; trigger: string | null; at: string }[];
    scheduled_change: { id: number; to_package_id: number; effective_on: string } | null;
    packages: { id: number; name: string; price_minor: number }[]; package_id: number;
}
const props = defineProps<{ service: Service; connectionId: number }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const taka = (m: number) => `৳${n(Math.trunc(m / 100))}`;
const reasons: Record<string, string> = {
    billing_overdue: 'Bill overdue', validity_expired: 'Validity expired', reseller_funds: 'Reseller balance', kyc_pending: 'KYC pending', manual_admin: 'Blocked by staff',
    abuse_legal: 'Abuse / legal', fraud_hold: 'Fraud check', customer_pause: 'Paused by customer', migration_hold: 'Migration',
};
const levelTone = (l: string) => (l === 'disabled' ? 'destructive' : l === 'restricted' ? 'secondary' : 'default');
const syncTone = (s: string) => (s === 'failed' ? 'destructive' : s === 'in_sync' ? 'default' : 'secondary');
const post = (name: string, data: Record<string, string> = {}) => router.post(route(name, { connection: props.connectionId }), data, { preserveScroll: true });
const promise = useForm({ until: '', note: '' });
const block = useForm({ reason: '', level: 'disabled', until: '' });
const pause = useForm({ until: '', note: '' });
const exempt = useForm({ reason: '', expires_on: '', mode: 'skip' });
const submit = (f: { post: (url: string, o?: object) => void; reset: () => void }, name: string) => f.post(route(name, { connection: props.connectionId }), { preserveScroll: true, onSuccess: () => f.reset() });
const open = ref<string | null>(null);
const toggle = (k: string) => (open.value = open.value === k ? null : k);

// package change with a preview of the cost
const pkg = reactive({ id: props.service.package_id, mode: 'immediate', quote: null as null | { adjustment_minor: number; effective_on: string; note: string }, error: '' });
const getQuote = async () => {
    pkg.error = '';
    pkg.quote = null;
    const url = route('admin.connections.package-quote', { connection: props.connectionId }) + `?package_id=${pkg.id}&mode=${pkg.mode}`;
    const r = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
    if (r.ok) pkg.quote = await r.json();
    else pkg.error = (await r.json().catch(() => ({ message: t('Not allowed.') }))).message ?? t('Not allowed.');
};
const applyPackage = () => router.post(route('admin.connections.package', { connection: props.connectionId }), { package_id: pkg.id, mode: pkg.mode }, { preserveScroll: true, onSuccess: () => (pkg.quote = null) });
</script>

<template>
    <Card>
        <CardHeader><CardTitle class="flex flex-wrap items-center gap-2 text-base">{{ t('Service') }}
            <Badge :variant="levelTone(service.level)">{{ t(String(service.level)) }}</Badge>
            <Badge :variant="syncTone(service.sync_status)">{{ t('router') }}: {{ service.sync_status }}</Badge>
        </CardTitle></CardHeader>
        <CardContent class="space-y-4 text-sm">
            <p v-if="page.props.flash" class="rounded-md border p-3">{{ page.props.flash }}</p>
            <InputError :message="errors.user" />
            <div class="space-y-1">
                <p class="font-medium">{{ t('Why') }}</p>
                <p v-if="!service.holds.length" class="text-muted-foreground">{{ t('Nothing is holding this line back.') }}</p>
                <div class="flex flex-wrap gap-2">
                    <Badge v-for="h in service.holds" :key="h.reason" :variant="h.counts ? levelTone(h.level) : 'outline'" :title="h.note ?? ''">
                        {{ t(reasons[h.reason] ?? h.reason) }}<template v-if="h.reason === 'billing_overdue' && service.overdue_minor"> {{ taka(service.overdue_minor) }}</template>
                        <template v-if="!h.counts && h.deferred_until"> · {{ t('waits until') }} {{ h.deferred_until }}</template>
                    </Badge>
                </div>
                <p v-if="service.promise" class="text-muted-foreground">{{ t('Promise to pay by') }} {{ service.promise.promised_until }}<template v-if="service.promise.note"> — {{ service.promise.note }}</template></p>
                <p v-if="service.exemption" class="text-muted-foreground">{{ t('Exempt until') }} {{ service.exemption.expires_on }} — {{ service.exemption.reason }}</p>
            </div>
            <p v-if="service.next" class="rounded-md border p-2">
                {{ t('Next') }}: <b>{{ service.next.at }}</b> — {{ service.next.after_deferral ? t('the hold takes effect again') : t('the line becomes') + ' ' + service.next.what }}
            </p>

            <div class="flex flex-wrap gap-2">
                <Button size="sm" variant="outline" @click="toggle('promise')">{{ t('Promise to pay') }}</Button>
                <Button v-if="service.holds.some((h) => h.reason === 'manual_admin')" size="sm" variant="outline" @click="post('admin.connections.unblock')">{{ t('Unblock') }}</Button>
                <Button v-else size="sm" variant="outline" @click="toggle('block')">{{ t('Block') }}</Button>
                <Button v-if="service.status === 'paused'" size="sm" variant="outline" @click="post('admin.connections.resume')">{{ t('Resume') }}</Button>
                <Button v-else-if="service.status === 'active'" size="sm" variant="outline" @click="toggle('pause')">{{ t('Pause') }}</Button>
                <Button size="sm" variant="outline" @click="toggle('exempt')">{{ t('Exempt') }}</Button>
                <Button size="sm" variant="outline" @click="toggle('package')">{{ t('Change package') }}</Button>
                <Button size="sm" variant="outline" @click="post('admin.connections.force-sync')">{{ t('Force sync') }}</Button>
            </div>

            <form v-if="open === 'promise'" class="flex flex-wrap items-end gap-2" @submit.prevent="submit(promise, 'admin.connections.promise')">
                <Input v-model="promise.until" type="date" class="w-44" /><Input v-model="promise.note" :placeholder="t('Note')" class="w-64" /><Button size="sm">{{ t('Save') }}</Button>
                <InputError :message="promise.errors.until" />
            </form>
            <form v-if="open === 'block'" class="flex flex-wrap items-end gap-2" @submit.prevent="submit(block, 'admin.connections.block')">
                <Input v-model="block.reason" :placeholder="t('Reason')" class="w-64" />
                <select v-model="block.level" class="rounded-md border bg-background px-2 py-2"><option value="disabled">{{ t('Disabled') }}</option><option value="restricted">{{ t('Restricted') }}</option></select>
                <Input v-model="block.until" type="date" class="w-44" :title="t('Optional end date')" /><Button size="sm" variant="destructive">{{ t('Block') }}</Button>
                <InputError :message="block.errors.reason" />
            </form>
            <form v-if="open === 'pause'" class="flex flex-wrap items-end gap-2" @submit.prevent="submit(pause, 'admin.connections.pause')">
                <Input v-model="pause.until" type="date" class="w-44" /><Input v-model="pause.note" :placeholder="t('Note')" class="w-64" /><Button size="sm">{{ t('Pause until this date') }}</Button>
                <InputError :message="pause.errors.until" />
            </form>
            <form v-if="open === 'exempt'" class="flex flex-wrap items-end gap-2" @submit.prevent="submit(exempt, 'admin.connections.exempt')">
                <Input v-model="exempt.reason" :placeholder="t('Reason (required)')" class="w-64" /><Input v-model="exempt.expires_on" type="date" class="w-44" />
                <select v-model="exempt.mode" class="rounded-md border bg-background px-2 py-2"><option value="skip">{{ t('Never limit') }}</option><option value="notify_only">{{ t('Only send SMS') }}</option></select><Button size="sm">{{ t('Save') }}</Button>
                <InputError :message="exempt.errors.reason || exempt.errors.expires_on" />
            </form>
            <div v-if="open === 'package'" class="space-y-2">
                <div class="flex flex-wrap items-end gap-2">
                    <select v-model="pkg.id" class="rounded-md border bg-background px-2 py-2" @change="pkg.quote = null"><option v-for="p in service.packages" :key="p.id" :value="p.id">{{ p.name }} — {{ taka(p.price_minor) }}</option></select>
                    <select v-model="pkg.mode" class="rounded-md border bg-background px-2 py-2" @change="pkg.quote = null"><option value="immediate">{{ t('Now') }}</option><option value="next_cycle">{{ t('From next period') }}</option></select>
                    <Button size="sm" variant="outline" @click="getQuote">{{ t('Preview') }}</Button>
                </div>
                <p v-if="pkg.error" class="text-destructive">{{ pkg.error }}</p>
                <div v-if="pkg.quote" class="space-y-2 rounded-md border p-2">
                    <p>{{ pkg.quote.note }} <template v-if="pkg.quote.adjustment_minor">{{ t('Charge') }}: <b>{{ taka(pkg.quote.adjustment_minor) }}</b>.</template> {{ t('Starts') }} {{ pkg.quote.effective_on }}.</p>
                    <Button size="sm" @click="applyPackage">{{ t('Confirm') }}</Button>
                </div>
                <p v-if="service.scheduled_change" class="text-muted-foreground">{{ t('A change is booked for') }} {{ service.scheduled_change.effective_on }}.
                    <Button size="sm" variant="link" @click="router.post(route('admin.service.package.cancel', { change: service.scheduled_change.id }), {}, { preserveScroll: true })">{{ t('Cancel it') }}</Button></p>
            </div>

            <div class="space-y-1">
                <p class="font-medium">{{ t('What happened') }}</p>
                <p v-if="!service.timeline.length" class="text-muted-foreground">{{ t('Nothing yet.') }}</p>
                <ul class="space-y-0.5 text-xs">
                    <li v-for="(e, i) in service.timeline" :key="i" class="text-muted-foreground"><span class="font-mono">{{ e.at }}</span> {{ e.type.replaceAll('_', ' ') }}<template v-if="e.to"> → {{ e.to }}</template><template v-if="e.reason"> ({{ e.reason }})</template></li>
                </ul>
            </div>
        </CardContent>
    </Card>
</template>
