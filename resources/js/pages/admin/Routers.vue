<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import StepUpCard from '@/components/StepUpCard.vue';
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

interface RouterRow {
    id: number; name: string; type: string; host: string; port: number; use_ssl: boolean; connectivity: string; pop_name: string | null;
    status: string; last_seen_at: string | null; ros_version: string | null; write_owner: string; mode: string;
    breaker_open: boolean; has_credentials: boolean; pending_commands: number;
}
interface Cmd { id: number; command: string; status: string; attempts: number; last_error: string | null; created_at: string; router: string }
interface Pop { id: number; name: string }
interface Zone { id: number; name: string; pops: Pop[] }
interface Branch { id: number; name: string; zones: Zone[] }
const props = defineProps<{ routers: RouterRow[]; commands: Cmd[]; types: string[]; tree: Branch[] }>();

const { t } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Routers'), href: '/admin/routers' }];
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';
const pops = computed(() => props.tree.flatMap((b) => b.zones.flatMap((z) => z.pops)));

const open = ref(false);
const form = useForm({ name: '', type: 'mikrotik', host: '', port: 8729 as number | '', use_ssl: true, connectivity: 'vpn', pop_id: '' as number | '', api_user: '', api_password: '', notes: '' });
const create = () => form.post(route('admin.routers.store'), { preserveScroll: true, onSuccess: () => { form.reset(); open.value = false; } });

const credFor = ref<number | null>(null);
const cred = useForm({ api_user: '', api_password: '' });
const saveCred = (id: number) => cred.put(route('admin.routers.credentials', { router: id }), { preserveScroll: true, onSuccess: () => { credFor.value = null; cred.reset(); } });

const test = (id: number) => router.post(route('admin.routers.test', { router: id }), {}, { preserveScroll: true });
const setMode = (id: number, mode: string) => router.put(route('admin.routers.mode', { router: id }), { mode }, { preserveScroll: true });
const setOwner = (id: number, owner: string) => {
    if (owner === 'new' && !confirm(t('From now on this system writes to the router. Continue?'))) return;
    router.put(route('admin.routers.write-owner', { router: id }), { owner }, { preserveScroll: true });
};
const cancel = (id: number) => router.post(route('admin.network-commands.cancel', { command: id }), {}, { preserveScroll: true });
const tone = (s: string) => (s === 'up' ? 'default' : s === 'down' ? 'destructive' : 'secondary');
const cmdTone = (s: string) => (s === 'succeeded' ? 'default' : s === 'dead' || s === 'failed' ? 'destructive' : 'secondary');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Routers')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <StepUpCard />
            <InputError :message="errors.user || errors.permission" />
            <div class="flex justify-end"><Button @click="open = !open">{{ t('Add router') }}</Button></div>

            <Card v-if="open">
                <CardHeader><CardTitle class="text-base">{{ t('New router') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-3" @submit.prevent="create">
                        <div class="grid gap-1"><Label>{{ t('Name') }}</Label><Input v-model="form.name" /><InputError :message="form.errors.name" /></div>
                        <div class="grid gap-1"><Label>{{ t('Type') }}</Label><select v-model="form.type" :class="sel"><option v-for="x in types" :key="x" :value="x">{{ t(x) }}</option></select></div>
                        <div class="grid gap-1"><Label>POP</Label><select v-model="form.pop_id" :class="sel"><option value="">—</option><option v-for="p in pops" :key="p.id" :value="p.id">{{ p.name }}</option></select></div>
                        <div class="grid gap-1"><Label>{{ t('Host / tunnel IP') }}</Label><Input v-model="form.host" /><InputError :message="form.errors.host" /></div>
                        <div class="grid gap-1"><Label>{{ t('API port') }}</Label><Input v-model="form.port" type="number" /></div>
                        <div class="grid gap-1">
                            <Label>{{ t('Connectivity') }}</Label>
                            <select v-model="form.connectivity" :class="sel"><option value="vpn">VPN</option><option value="public_api">{{ t('Public API (SSL only)') }}</option></select>
                        </div>
                        <div class="grid gap-1"><Label>{{ t('API user') }}</Label><Input v-model="form.api_user" autocomplete="off" /></div>
                        <div class="grid gap-1"><Label>{{ t('API password') }}</Label><Input v-model="form.api_password" type="password" autocomplete="new-password" /></div>
                        <label class="flex items-center gap-2 pt-6 text-sm"><input v-model="form.use_ssl" type="checkbox" /> API-SSL</label>
                        <div class="md:col-span-3"><Button :disabled="form.processing">{{ t('Create') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardContent class="p-0">
                    <p v-if="!routers.length" class="p-4 text-sm text-muted-foreground">{{ t('No routers yet.') }}</p>
                    <table v-else class="w-full text-sm">
                        <thead class="border-b text-left text-muted-foreground">
                            <tr><th class="p-3">{{ t('Name') }}</th><th class="p-3">{{ t('Address') }}</th><th class="p-3">{{ t('Status') }}</th><th class="p-3">{{ t('Mode') }}</th><th class="p-3">{{ t('Writes by') }}</th><th class="p-3" /></tr>
                        </thead>
                        <tbody>
                            <template v-for="r in routers" :key="r.id">
                                <tr class="border-b align-top last:border-0">
                                    <td class="p-3"><Link :href="route('admin.routers.show', { router: r.id })" class="font-medium underline">{{ r.name }}</Link><div class="text-xs text-muted-foreground">{{ t(String(r.type)) }} {{ r.ros_version }} {{ r.pop_name }}</div></td>
                                    <td class="p-3 font-mono text-xs">{{ r.host }}:{{ r.port }}<div class="text-muted-foreground">{{ r.connectivity }}</div></td>
                                    <td class="p-3">
                                        <Badge :variant="tone(r.status)">{{ t(String(r.status)) }}</Badge>
                                        <Badge v-if="r.breaker_open" variant="destructive" class="ml-1">{{ t('breaker open') }}</Badge>
                                        <div v-if="r.pending_commands" class="text-xs text-muted-foreground">{{ r.pending_commands }} {{ t('waiting') }}</div>
                                    </td>
                                    <td class="p-3">
                                        <select :class="sel" :value="r.mode" @change="setMode(r.id, ($event.target as HTMLSelectElement).value)"><option value="shadow">{{ t('shadow') }}</option><option value="normal">{{ t('normal') }}</option></select>
                                    </td>
                                    <td class="p-3">
                                        <select :class="sel" :value="r.write_owner" @change="setOwner(r.id, ($event.target as HTMLSelectElement).value)"><option value="legacy">{{ t('old system') }}</option><option value="new">{{ t('this system') }}</option></select>
                                    </td>
                                    <td class="space-x-2 p-3 text-right">
                                        <Button size="sm" variant="outline" :disabled="!r.has_credentials" @click="test(r.id)">{{ t('Test') }}</Button>
                                        <Button size="sm" variant="ghost" @click="credFor = credFor === r.id ? null : r.id">{{ t('Credentials') }}</Button>
                                    </td>
                                </tr>
                                <tr v-if="credFor === r.id" class="border-b bg-muted/30">
                                    <td colspan="6" class="p-3">
                                        <form class="flex flex-wrap items-end gap-2" @submit.prevent="saveCred(r.id)">
                                            <Input v-model="cred.api_user" class="w-44" :placeholder="t('API user')" autocomplete="off" />
                                            <Input v-model="cred.api_password" class="w-52" type="password" :placeholder="t('API password')" autocomplete="new-password" />
                                            <Button size="sm" :disabled="cred.processing">{{ t('Save') }}</Button>
                                            <InputError :message="cred.errors.api_user || errors.user" />
                                        </form>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Recent router commands') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <p v-if="!commands.length" class="p-4 text-sm text-muted-foreground">{{ t('Nothing queued yet.') }}</p>
                    <table v-else class="w-full text-sm">
                        <tbody>
                            <tr v-for="c in commands" :key="c.id" class="border-b last:border-0">
                                <td class="p-3 font-mono text-xs">#{{ c.id }}</td>
                                <td class="p-3">{{ c.router }}</td>
                                <td class="p-3">{{ c.command }}</td>
                                <td class="p-3"><Badge :variant="cmdTone(c.status)">{{ t(String(c.status)) }}</Badge></td>
                                <td class="p-3 text-xs text-muted-foreground">{{ c.last_error }}</td>
                                <td class="p-3 text-right"><Button v-if="c.status === 'pending'" size="sm" variant="ghost" @click="cancel(c.id)">{{ t('Cancel') }}</Button></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
