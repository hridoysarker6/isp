<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import ContactQr from '@/components/ContactQr.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Ticket { id: number; ticket_no: string; subject: string; category: string; reason_code: string | null; reason: string | null; priority: string; status: string; source: string; zone_id: number | null; zone: string | null; technician: string | null; assigned_to: number | null; customer: string; customer_code: string; created_at: string }
interface Detail { ticket: Ticket & { body: string | null }; comments: { id: number; body: string; created_at: string }[] }
interface Tech { id: number; name: string; zones: string[]; zone_ids: number[]; open: number; done_today: number; overloaded: boolean }
interface Reason { code: string; name: string; is_active: boolean }
const props = defineProps<{ tickets: Ticket[]; status: string; zoneFilter: number; reasonFilter: string; detail: Detail | null; categories: string[]; reasons: Reason[]; zones: { id: number; name: string }[]; technicians: Tech[]; loadWarn: number; isDispatcher: boolean }>();

const { t } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Tickets'), href: '/admin/tickets' }];
const form = useForm({ customer_code: '', subject: '', body: '', category: 'general', priority: 'normal', reason: 'other' });
const activeReasons = computed(() => props.reasons.filter((r) => r.is_active));
const create = () => form.post(route('admin.tickets.store'), { onSuccess: () => form.reset() });
const note = useForm({ body: '' });
const addNote = (id: number) => note.post(route('admin.tickets.comment', { ticket: id }), { preserveScroll: true, onSuccess: () => note.reset() });
const act = (name: string, id: number) => router.post(route(name, { ticket: id }), {}, { preserveScroll: true });
const open = (id: number) => router.get(route('admin.tickets'), { status: props.status, open: id }, { preserveScroll: true });
const filter = (s: string) => router.get(route('admin.tickets'), { status: s, zone: props.zoneFilter || undefined, reason: props.reasonFilter || undefined });
const refilter = (zone: string, reason: string) => router.get(route('admin.tickets'), { status: props.status, zone: zone || undefined, reason: reason || undefined });
const pickZone = (e: Event) => {
    const v = (e.target as HTMLSelectElement).value;
    refilter(v === '0' ? '' : v, props.reasonFilter);
};
const pickReason = (e: Event) => refilter(props.zoneFilter ? String(props.zoneFilter) : '', (e.target as HTMLSelectElement).value);
const assignTo =(id: number, userId: number) => router.post(route('admin.tickets.assign', { ticket: id }), { user_id: userId }, { preserveScroll: true });
// Technicians of the ticket's own zone first, then lightest load.
const suggested = computed(() => {
    const z = props.detail?.ticket.zone_id ?? null;
    return [...props.technicians].sort((a, b) => Number(z !== null && b.zone_ids.includes(z)) - Number(z !== null && a.zone_ids.includes(z)) || a.open - b.open);
});
const zoneForm = useForm({ zone_ids: [] as number[] });
const editing = ref<number | null>(null);
const editZones = (t: Tech) => { editing.value = t.id; zoneForm.zone_ids = [...t.zone_ids]; };
const saveZones = () => zoneForm.put(route('admin.technicians.zones', { user: editing.value as number }), { preserveScroll: true, onSuccess: () => (editing.value = null) });
const reasonForm = useForm({ name: '' });
const addReason = () => reasonForm.post(route('admin.ticket-reasons.add'), { preserveScroll: true, onSuccess: () => reasonForm.reset() });
const toggleReason = (code: string) => router.post(route('admin.ticket-reasons.toggle', { code }), {}, { preserveScroll: true });
const tone = (p: string) => (p === 'high' ? 'destructive' : 'secondary');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Tickets')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Open a ticket') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-2 md:grid-cols-7" @submit.prevent="create">
                        <Input v-model="form.customer_code" :placeholder="t('Customer code')" class="md:col-span-1" />
                        <Input v-model="form.subject" :placeholder="t('Subject')" class="md:col-span-2" />
                        <select v-model="form.category" class="rounded-md border bg-background px-2 text-sm"><option v-for="c in categories" :key="c" :value="c">{{ t(c) }}</option></select>
                        <select v-model="form.reason" class="rounded-md border bg-background px-2 text-sm" :title="t('Reason')"><option v-for="r in activeReasons" :key="r.code" :value="r.code">{{ r.name }}</option></select>
                        <select v-model="form.priority" class="rounded-md border bg-background px-2 text-sm"><option value="low">{{ t('low') }}</option><option value="normal">{{ t('normal') }}</option><option value="high">{{ t('high') }}</option></select>
                        <Button size="sm">{{ t('Open') }}</Button>
                        <textarea v-model="form.body" rows="2" class="w-full rounded-md border bg-background p-2 text-sm md:col-span-7" :placeholder="t('Details')" />
                    </form>
                    <InputError :message="form.errors.customer_code || form.errors.subject" />
                </CardContent>
            </Card>

            <Card v-if="isDispatcher && technicians.length">
                <CardHeader><CardTitle class="text-base">{{ t('Technicians') }}</CardTitle></CardHeader>
                <CardContent class="space-y-2 text-sm">
                    <div v-for="k in technicians" :key="k.id" class="flex flex-wrap items-center justify-between gap-2 border-b pb-2 last:border-0">
                        <span class="font-medium">{{ k.name }} <span class="text-xs font-normal text-muted-foreground">{{ k.zones.length ? k.zones.join(', ') : t('No area set') }}</span></span>
                        <span class="flex items-center gap-2">
                            <Badge :variant="k.overloaded ? 'destructive' : 'secondary'">{{ t('Open') }}: {{ k.open }}</Badge><Badge variant="secondary">{{ t('Today finished') }}: {{ k.done_today }}</Badge>
                            <Button size="sm" variant="ghost" @click="editZones(k)">{{ t('Areas') }}</Button>
                        </span>
                        <form v-if="editing === k.id" class="flex w-full flex-wrap items-center gap-3" @submit.prevent="saveZones">
                            <label v-for="z in zones" :key="z.id" class="flex items-center gap-1 text-xs"><input v-model="zoneForm.zone_ids" type="checkbox" :value="z.id" />{{ z.name }}</label>
                            <Button size="sm">{{ t('Save') }}</Button>
                        </form>
                    </div>
                </CardContent>
            </Card>

            <div class="flex flex-wrap items-center gap-2">
                <Button v-for="s in ['open', 'closed', 'all']" :key="s" size="sm" :variant="status === s ? 'default' : 'outline'" @click="filter(s)">{{ t(s) }}</Button>
                <template v-if="isDispatcher">
                    <select :value="zoneFilter" class="rounded-md border bg-background px-2 py-1 text-sm" @change="pickZone"><option value="0">{{ t('All areas') }}</option><option v-for="z in zones" :key="z.id" :value="z.id">{{ z.name }}</option></select>
                    <select :value="reasonFilter" class="rounded-md border bg-background px-2 py-1 text-sm" @change="pickReason"><option value="">{{ t('All reasons') }}</option><option v-for="r in reasons" :key="r.code" :value="r.code">{{ r.name }}</option></select>
                </template>
            </div>

            <div class="grid gap-6 md:grid-cols-2">
                <Card>
                    <CardContent class="p-0">
                        <p v-if="!tickets.length" class="p-4 text-sm text-muted-foreground">{{ t('No tickets.') }}</p>
                        <button v-for="k in tickets" :key="k.id" class="flex w-full items-start justify-between gap-2 border-b p-3 text-left text-sm last:border-0 hover:bg-muted/50" @click="open(k.id)">
                            <span><span class="font-mono text-xs text-muted-foreground">{{ k.ticket_no }}</span> {{ k.subject }}<br /><span class="text-xs text-muted-foreground">{{ k.customer }} · {{ k.zone }} · {{ k.reason }} · {{ k.created_at }}<template v-if="k.technician"> · {{ k.technician }}</template><template v-if="k.source === 'customer'"> · {{ t('from the customer') }}</template></span></span>
                            <span class="flex gap-1"><Badge :variant="tone(k.priority)">{{ t(String(k.priority)) }}</Badge><Badge variant="secondary">{{ t(String(k.status)) }}</Badge></span>
                        </button>
                    </CardContent>
                </Card>
                <Card v-if="detail">
                    <CardHeader><CardTitle class="text-base">{{ detail.ticket.ticket_no }} — {{ detail.ticket.subject }}</CardTitle></CardHeader>
                    <CardContent class="space-y-3 text-sm">
                        <p class="text-xs text-muted-foreground">{{ detail.ticket.zone }} · {{ detail.ticket.reason }} · {{ detail.ticket.technician ?? t('Not assigned') }}</p>
                        <p class="whitespace-pre-line">{{ detail.ticket.body }}</p>
                        <ContactQr :url="route('admin.tickets.contact', { ticket: detail.ticket.id })" />
                        <div v-for="c in detail.comments" :key="c.id" class="rounded-md border p-2">{{ c.body }}<div class="text-xs text-muted-foreground">{{ c.created_at }}</div></div>
                        <template v-if="detail.ticket.status !== 'closed'">
                            <form class="flex gap-2" @submit.prevent="addNote(detail.ticket.id)"><Input v-model="note.body" :placeholder="t('Add a note')" /><Button size="sm" variant="outline">{{ t('Add') }}</Button></form>
                            <div v-if="isDispatcher" class="space-y-1">
                                <p class="text-xs text-muted-foreground">{{ t('Give to') }}</p>
                                <button v-for="k in suggested" :key="k.id" class="flex w-full items-center justify-between rounded-md border px-2 py-1 text-left text-xs hover:bg-muted/50" @click="assignTo(detail.ticket.id, k.id)">
                                    <span>{{ k.name }}<template v-if="detail.ticket.zone_id !== null && k.zone_ids.includes(detail.ticket.zone_id)"> · {{ t('same area') }}</template></span>
                                    <Badge :variant="k.overloaded ? 'destructive' : 'secondary'">{{ k.open }}</Badge>
                                </button>
                            </div>
                            <div class="flex gap-2"><Button v-if="isDispatcher" size="sm" variant="outline" @click="act('admin.tickets.assign', detail.ticket.id)">{{ t('Take it') }}</Button><Button size="sm" @click="act('admin.tickets.close', detail.ticket.id)">{{ t('Close') }}</Button></div>
                        </template>
                    </CardContent>
                </Card>
            </div>

            <Card v-if="isDispatcher">
                <CardHeader><CardTitle class="text-base">{{ t('Ticket reasons') }}</CardTitle></CardHeader>
                <CardContent class="space-y-2 text-sm">
                    <div class="flex flex-wrap gap-2"><Button v-for="r in reasons" :key="r.code" size="sm" :variant="r.is_active ? 'secondary' : 'outline'" :class="r.is_active ? '' : 'line-through opacity-60'" :disabled="r.code === 'other'" @click="toggleReason(r.code)">{{ r.name }}</Button></div>
                    <form class="flex gap-2" @submit.prevent="addReason"><Input v-model="reasonForm.name" :placeholder="t('New reason')" /><Button size="sm" variant="outline">{{ t('Add') }}</Button></form>
                    <InputError :message="reasonForm.errors.name || errors.user" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
