<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Run {
    id: number; kind: string; status: string; candidates: number; executed: number; skipped: Record<string, number>; started_at: string;
    preview: { count: number; threshold: number; expected: number | null; basis: string; list: { connection_id: number; customer: string; amount_minor: number; since: string }[] } | null;
}
interface Overview {
    counts: { restricted: number; disabled: number; sync_failed: number; sync_pending: number };
    runs: Run[];
    tomorrow: { connection_id: number; customer: string; code: string; amount_minor: number; since: string }[];
    terminate_candidates: { connection_id: number; customer: string; disabled_days: number }[];
    ingestion: { gating: Record<string, string>; gating_why: Record<string, string>; escalated: Record<string, string> };
    outages: { id: number; title: string; started_at: string }[];
    exemptions: { id: number; name: string; code: string; reason: string; expires_on: string; mode: string }[];
    promises: { id: number; name: string; code: string; promised_until: string; note: string | null }[];
    sync_failed: { id: number; customer_id: number; name: string; pppoe_username: string | null; service_level: string }[];
}
const props = defineProps<{ overview: Overview }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Service automation'), href: '/admin/service' }];
const taka = (m: number) => `৳${n(Math.trunc(m / 100))}`;
const post = (name: string, params: Record<string, unknown> = {}, data: Record<string, string> = {}) => router.post(route(name, params), data, { preserveScroll: true });
const outage = useForm({ title: '' });
const openOutage = () => outage.post(route('admin.service.outage.open'), { preserveScroll: true, onSuccess: () => outage.reset() });
const tone = (s: string) => (s === 'held_for_approval' ? 'destructive' : s === 'completed' || s === 'approved' ? 'default' : 'secondary');
const guards: Record<string, string> = {
    exempt: 'Exempt', notify_only: 'Notify only', promise: 'Promise', below_min_due: 'Below minimum', outage: 'Outage', ingestion_unhealthy: 'Payments unseen',
    unmatched_payment: 'Unmatched payment', no_warning: 'No warning sent', disabled_for_scope: 'Switched off',
};
const reasonText = (s: Record<string, number>) => Object.entries(s).map(([k, v]) => `${t(guards[k] ?? k)}: ${n(v)}`).join(' · ');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Service automation')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />

            <div class="grid gap-3 md:grid-cols-4">
                <Card v-for="[k, v] in [[t('Restricted'), props.overview.counts.restricted], [t('Disabled'), props.overview.counts.disabled], [t('Sync pending'), props.overview.counts.sync_pending], [t('Sync failed'), props.overview.counts.sync_failed]]" :key="k">
                    <CardHeader class="pb-1"><CardTitle class="text-sm font-normal text-muted-foreground">{{ k }}</CardTitle></CardHeader>
                    <CardContent class="text-2xl font-semibold">{{ n(v as number) }}</CardContent>
                </Card>
            </div>

            <Card v-if="Object.keys(overview.ingestion.gating).length || Object.keys(overview.ingestion.escalated).length">
                <CardHeader><CardTitle class="text-base">{{ t('Payments we cannot see') }}</CardTitle></CardHeader>
                <CardContent class="space-y-1 text-sm">
                    <p v-for="(why, id) in overview.ingestion.gating_why" :key="id">⏸ {{ overview.ingestion.gating[id] ?? id }}: {{ why }}. {{ t('Customers who pay there are not limited for now.') }}</p>
                    <p v-for="(why, id) in overview.ingestion.escalated" :key="'e' + id" class="text-destructive">⚠ #{{ id }}: {{ why }}. {{ t('Silent for too long: the pause is over. Decide whether to continue.') }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader class="flex-row items-center justify-between space-y-0">
                    <CardTitle class="text-base">{{ t('Daily runs') }}</CardTitle>
                    <div class="flex gap-2">
                        <Button size="sm" variant="outline" @click="post('admin.service.dry-run', {}, { kind: 'due' })">{{ t('Dry run: invoices') }}</Button>
                        <Button size="sm" variant="outline" @click="post('admin.service.dry-run', {}, { kind: 'expiry' })">{{ t('Dry run: validity') }}</Button>
                    </div>
                </CardHeader>
                <CardContent class="p-0">
                    <p v-if="!overview.runs.length" class="p-4 text-sm text-muted-foreground">{{ t('No run yet. The first one is at 10:00.') }}</p>
                    <div v-for="r in overview.runs" :key="r.id" class="space-y-2 border-b p-3 text-sm last:border-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <Badge :variant="tone(r.status)">{{ t(String(r.status)) }}</Badge><span class="font-medium">{{ t(String(r.kind)) }}</span>
                            <span class="text-muted-foreground">{{ r.started_at }}</span>
                            <span>{{ t('Candidates') }}: {{ n(r.candidates) }} · {{ t('Limited') }}: {{ n(r.executed) }}</span>
                            <span v-if="Object.keys(r.skipped).length" class="text-muted-foreground">{{ reasonText(r.skipped) }}</span>
                        </div>
                        <div v-if="r.status === 'held_for_approval' && r.preview" class="space-y-2 rounded-md border border-destructive/40 p-3">
                            <p>
                                {{ t('This is more than usual and nobody has been limited.') }}
                                {{ t('Today') }}: {{ n(r.preview.count) }},
                                <template v-if="r.preview.expected !== null">{{ t('usual') }}: {{ n(r.preview.expected) }},</template>
                                {{ t('limit') }}: {{ n(r.preview.threshold) }}.
                            </p>
                            <ul class="max-h-40 overflow-auto text-xs text-muted-foreground">
                                <li v-for="p in r.preview.list" :key="p.connection_id">{{ p.customer }} — {{ taka(p.amount_minor) }} ({{ p.since }})</li>
                            </ul>
                            <div class="flex gap-2">
                                <Button size="sm" variant="destructive" @click="post('admin.service.approve', { run: r.id })">{{ t('Approve and limit them') }}</Button>
                                <Button size="sm" variant="outline" @click="post('admin.service.cancel', { run: r.id })">{{ t('Cancel the run') }}</Button>
                            </div>
                        </div>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Limited tomorrow') }} ({{ n(overview.tomorrow.length) }})</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <p v-if="!overview.tomorrow.length" class="p-4 text-sm text-muted-foreground">{{ t('Nobody is due to be limited tomorrow.') }}</p>
                    <table v-else class="w-full text-sm"><tbody>
                        <tr v-for="r in overview.tomorrow" :key="r.connection_id" class="border-b last:border-0">
                            <td class="p-3">{{ r.customer }} <span class="font-mono text-xs text-muted-foreground">{{ r.code }}</span></td><td class="p-3">{{ taka(r.amount_minor) }}</td><td class="p-3 text-muted-foreground">{{ r.since }}</td>
                        </tr>
                    </tbody></table>
                </CardContent>
            </Card>

            <div class="grid gap-6 md:grid-cols-2">
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Open outages') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-3 text-sm">
                        <p class="text-muted-foreground">{{ t('While an outage is open nobody is limited for unpaid bills.') }}</p>
                        <div v-for="o in overview.outages" :key="o.id" class="flex items-center justify-between"><span>{{ o.title }} <span class="text-xs text-muted-foreground">{{ o.started_at }}</span></span><Button size="sm" variant="outline" @click="post('admin.service.outage.close', { outage: o.id })">{{ t('Close') }}</Button></div>
                        <form class="flex gap-2" @submit.prevent="openOutage"><Input v-model="outage.title" :placeholder="t('What happened?')" /><Button size="sm">{{ t('Open') }}</Button></form>
                        <InputError :message="outage.errors.title" />
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Waiting for the router') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-1 text-sm">
                        <p v-if="!overview.sync_failed.length" class="text-muted-foreground">{{ t('Every limited line matches the router.') }}</p>
                        <p v-for="c in overview.sync_failed" :key="c.id"><a class="underline" :href="`/customers/${c.customer_id}/connections/${c.id}`">{{ c.name }} ({{ c.pppoe_username }})</a> — {{ c.service_level }}</p>
                    </CardContent>
                </Card>
            </div>

            <div class="grid gap-6 md:grid-cols-2">
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Promises to pay') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-2 text-sm">
                        <p v-if="!overview.promises.length" class="text-muted-foreground">{{ t('None running.') }}</p>
                        <div v-for="p in overview.promises" :key="p.id" class="flex items-center justify-between"><span>{{ p.name }} — {{ p.promised_until }}</span><Button size="sm" variant="outline" @click="post('admin.service.promise.cancel', { promise: p.id })">{{ t('Cancel') }}</Button></div>
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Exemptions') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-2 text-sm">
                        <p v-if="!overview.exemptions.length" class="text-muted-foreground">{{ t('None.') }}</p>
                        <div v-for="e in overview.exemptions" :key="e.id" class="flex items-center justify-between gap-2"><span>{{ e.name }} — {{ e.reason }} ({{ t('until') }} {{ e.expires_on }})</span><Button size="sm" variant="outline" @click="post('admin.service.exemption.revoke', { exemption: e.id })">{{ t('Remove') }}</Button></div>
                    </CardContent>
                </Card>
            </div>

            <Card v-if="overview.terminate_candidates.length">
                <CardHeader><CardTitle class="text-base">{{ t('Disabled for a long time') }}</CardTitle></CardHeader>
                <CardContent class="space-y-1 text-sm">
                    <p class="text-muted-foreground">{{ t('A person decides whether to terminate. Nothing is terminated automatically.') }}</p>
                    <p v-for="c in overview.terminate_candidates" :key="c.connection_id">{{ c.customer }} — {{ n(c.disabled_days) }} {{ t('days') }}</p>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
