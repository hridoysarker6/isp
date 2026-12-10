<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import StepUpCard from '@/components/StepUpCard.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Finding { id: number; kind: string; desired: string | null; actual: string | null; action: string; detected_at: string }
interface Session { username: string; ip: string | null; caller_mac: string | null; uptime_sec: number; customer: string | null; customer_id: number | null }
interface Snap { id: number; kind: string; secret_count: number; taken_at: string }
interface Discovery { secrets: number; matched: number; unknown: string[]; missing: string[]; profiles: number; pools: number }
const props = defineProps<{
    rt: { id: number; name: string; type: string; host: string; port: number; status: string; mode: string; write_owner: string; connectivity: string; breaker_open: boolean; ros_version: string | null; last_seen_at: string | null };
    sessions: Session[]; findings: Finding[]; snapshots: Snap[];
    tunnel: { status: string; tunnel_ip: string; last_handshake_at: string | null } | null;
    script: string | null; discovery: Discovery | null;
}>();

const { t } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Routers'), href: '/admin/routers' }, { title: props.rt.name, href: `/admin/routers/${props.rt.id}` }];

const post = (name: string, params: Record<string, number> = {}) =>
    router.post(route(name, { router: props.rt.id, ...params }), {}, { preserveScroll: true });
const pool = useForm({ pool: '' });
const assign = useForm({ username: '' });
const rollback = (id: number) => {
    if (confirm(t('Restore missing secrets and settings from this snapshot? Nothing is deleted.'))) post('admin.routers.rollback', { snapshot: id });
};
const adopt = (id: number) => router.post(route('admin.findings.adopt', { finding: id }), {}, { preserveScroll: true });
const uptime = (s: number) => `${Math.floor(s / 3600)}h ${Math.floor((s % 3600) / 60)}m`;
const tone = (s: string) => (s === 'up' ? 'default' : s === 'down' ? 'destructive' : 'secondary');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="rt.name" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <StepUpCard />
            <InputError :message="errors.user || errors.permission" />

            <Card>
                <CardHeader><CardTitle class="text-base">{{ rt.name }} <Badge :variant="tone(rt.status)" class="ml-2">{{ t(String(rt.status)) }}</Badge></CardTitle></CardHeader>
                <CardContent class="space-y-1 text-sm">
                    <div class="font-mono text-xs">{{ t(String(rt.type)) }} {{ rt.ros_version }} · {{ rt.host }}:{{ rt.port }} · {{ rt.connectivity }}</div>
                    <div>{{ t('Mode') }}: {{ t(String(rt.mode)) }} · {{ t('Writes by') }}: {{ rt.write_owner }}</div>
                    <div v-if="rt.breaker_open" class="text-destructive">{{ t('breaker open') }}</div>
                    <div class="flex flex-wrap gap-2 pt-2">
                        <Button size="sm" variant="outline" @click="post('admin.routers.test')">{{ t('Test') }}</Button>
                        <Button size="sm" variant="outline" @click="post('admin.routers.discover')">{{ t('Read-only scan') }}</Button>
                        <Button size="sm" variant="outline" @click="post('admin.routers.poll')">{{ t('Refresh sessions') }}</Button>
                        <Button size="sm" variant="outline" @click="post('admin.routers.reconcile')">{{ t('Check for differences') }}</Button>
                        <Button size="sm" variant="outline" @click="post('admin.routers.snapshot')">{{ t('Take snapshot') }}</Button>
                    </div>
                </CardContent>
            </Card>

            <Card v-if="discovery">
                <CardHeader><CardTitle class="text-base">{{ t('Scan result') }}</CardTitle></CardHeader>
                <CardContent class="space-y-1 text-sm">
                    <div>{{ discovery.secrets }} {{ t('secrets') }} · {{ discovery.matched }} {{ t('match our customers') }} · {{ discovery.profiles }} {{ t('profiles') }} · {{ discovery.pools }} {{ t('pools') }}</div>
                    <div v-if="discovery.unknown.length">{{ t('Not in our system') }}: <span class="font-mono text-xs">{{ discovery.unknown.join(', ') }}</span></div>
                    <div v-if="discovery.missing.length">{{ t('In our system, not on the router') }}: <span class="font-mono text-xs">{{ discovery.missing.join(', ') }}</span></div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Sync to router') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <p class="text-muted-foreground">{{ t('These are queued, not sent at once. While the router is in shadow mode or the old system writes to it, nothing leaves.') }}</p>
                    <form class="flex flex-wrap items-center gap-2" @submit.prevent="pool.post(route('admin.routers.sync-profiles', { router: rt.id }), { preserveScroll: true })">
                        <Input v-model="pool.pool" class="w-48" :placeholder="t('Address pool (optional)')" />
                        <Button size="sm" :disabled="pool.processing">{{ t('Sync profiles') }}</Button>
                        <Button type="button" size="sm" variant="outline" @click="post('admin.routers.sync-secrets')">{{ t('Sync PPPoE secrets') }}</Button>
                    </form>
                    <form class="flex flex-wrap items-center gap-2" @submit.prevent="assign.post(route('admin.routers.assign', { router: rt.id }), { preserveScroll: true, onSuccess: () => assign.reset() })">
                        <Input v-model="assign.username" class="w-48" :placeholder="t('PPPoE username')" />
                        <Button size="sm" variant="outline" :disabled="assign.processing">{{ t('Put this connection on the router') }}</Button>
                        <InputError :message="assign.errors.username" />
                    </form>
                </CardContent>
            </Card>

            <Card v-if="rt.connectivity === 'vpn'">
                <CardHeader><CardTitle class="text-base">{{ t('VPN tunnel') }}</CardTitle></CardHeader>
                <CardContent class="space-y-2 text-sm">
                    <div v-if="tunnel">{{ tunnel.tunnel_ip }} <Badge :variant="tone(tunnel.status)">{{ t(String(tunnel.status)) }}</Badge> <span class="text-xs text-muted-foreground">{{ tunnel.last_handshake_at ?? t('no handshake yet') }}</span></div>
                    <Button size="sm" variant="outline" @click="post('admin.routers.tunnel')">{{ tunnel ? t('Rotate key and show script') : t('Create tunnel and show script') }}</Button>
                    <pre v-if="script" class="overflow-x-auto rounded-md border bg-muted/40 p-3 text-xs">{{ script }}</pre>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Differences found') }} ({{ findings.length }})</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <p v-if="!findings.length" class="p-4 text-sm text-muted-foreground">{{ t('Router matches our records.') }}</p>
                    <table v-else class="w-full text-sm">
                        <tbody>
                            <tr v-for="f in findings" :key="f.id" class="border-b last:border-0">
                                <td class="p-3"><Badge variant="secondary">{{ t(String(f.kind)) }}</Badge></td>
                                <td class="p-3 font-mono text-xs">{{ f.actual ?? f.desired }}</td>
                                <td class="p-3 text-xs text-muted-foreground">{{ f.action }} · {{ f.detected_at }}</td>
                                <td class="p-3 text-right"><Button size="sm" variant="ghost" @click="adopt(f.id)">{{ t('Accept as is') }}</Button></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Online now') }} ({{ sessions.length }})</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <p v-if="!sessions.length" class="p-4 text-sm text-muted-foreground">{{ t('Nobody online, or sessions not read yet.') }}</p>
                    <table v-else class="w-full text-sm">
                        <tbody>
                            <tr v-for="s in sessions" :key="s.username" class="border-b last:border-0">
                                <td class="p-3 font-mono text-xs">{{ s.username }}</td>
                                <td class="p-3"><Link v-if="s.customer_id" :href="route('customers.show', { customer: s.customer_id })">{{ s.customer }}</Link></td>
                                <td class="p-3 font-mono text-xs">{{ s.ip }}</td>
                                <td class="p-3 text-xs text-muted-foreground">{{ uptime(s.uptime_sec) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Snapshots') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <p v-if="!snapshots.length" class="p-4 text-sm text-muted-foreground">{{ t('No snapshot yet.') }}</p>
                    <table v-else class="w-full text-sm">
                        <tbody>
                            <tr v-for="s in snapshots" :key="s.id" class="border-b last:border-0">
                                <td class="p-3">#{{ s.id }} <Badge variant="secondary">{{ t(String(s.kind)) }}</Badge></td>
                                <td class="p-3">{{ s.secret_count }} {{ t('secrets') }}</td>
                                <td class="p-3 text-xs text-muted-foreground">{{ s.taken_at }}</td>
                                <td class="p-3 text-right"><Button size="sm" variant="ghost" @click="rollback(s.id)">{{ t('Restore') }}</Button></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
