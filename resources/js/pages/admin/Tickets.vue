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

interface Ticket { id: number; ticket_no: string; subject: string; category: string; priority: string; status: string; source: string; customer: string; customer_code: string; created_at: string }
interface Detail { ticket: Ticket & { body: string | null }; comments: { id: number; body: string; created_at: string }[] }
const props = defineProps<{ tickets: Ticket[]; status: string; detail: Detail | null; categories: string[] }>();

const { t } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Tickets'), href: '/admin/tickets' }];
const form = useForm({ customer_code: '', subject: '', body: '', category: 'general', priority: 'normal' });
const create = () => form.post(route('admin.tickets.store'), { onSuccess: () => form.reset() });
const note = useForm({ body: '' });
const addNote = (id: number) => note.post(route('admin.tickets.comment', { ticket: id }), { preserveScroll: true, onSuccess: () => note.reset() });
const act = (name: string, id: number) => router.post(route(name, { ticket: id }), {}, { preserveScroll: true });
const open = (id: number) => router.get(route('admin.tickets'), { status: props.status, open: id }, { preserveScroll: true });
const filter = (s: string) => router.get(route('admin.tickets'), { status: s });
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
                    <form class="grid gap-2 md:grid-cols-6" @submit.prevent="create">
                        <Input v-model="form.customer_code" :placeholder="t('Customer code')" class="md:col-span-1" />
                        <Input v-model="form.subject" :placeholder="t('Subject')" class="md:col-span-2" />
                        <select v-model="form.category" class="rounded-md border bg-background px-2 text-sm"><option v-for="c in categories" :key="c" :value="c">{{ t(c) }}</option></select>
                        <select v-model="form.priority" class="rounded-md border bg-background px-2 text-sm"><option value="low">{{ t('low') }}</option><option value="normal">{{ t('normal') }}</option><option value="high">{{ t('high') }}</option></select>
                        <Button size="sm">{{ t('Open') }}</Button>
                        <textarea v-model="form.body" rows="2" class="w-full rounded-md border bg-background p-2 text-sm md:col-span-6" :placeholder="t('Details')" />
                    </form>
                    <InputError :message="form.errors.customer_code || form.errors.subject" />
                </CardContent>
            </Card>

            <div class="flex gap-2"><Button v-for="s in ['open', 'closed', 'all']" :key="s" size="sm" :variant="status === s ? 'default' : 'outline'" @click="filter(s)">{{ t(s) }}</Button></div>

            <div class="grid gap-6 md:grid-cols-2">
                <Card>
                    <CardContent class="p-0">
                        <p v-if="!tickets.length" class="p-4 text-sm text-muted-foreground">{{ t('No tickets.') }}</p>
                        <button v-for="k in tickets" :key="k.id" class="flex w-full items-start justify-between gap-2 border-b p-3 text-left text-sm last:border-0 hover:bg-muted/50" @click="open(k.id)">
                            <span><span class="font-mono text-xs text-muted-foreground">{{ k.ticket_no }}</span> {{ k.subject }}<br /><span class="text-xs text-muted-foreground">{{ k.customer }} · {{ k.created_at }}<template v-if="k.source === 'customer'"> · {{ t('from the customer') }}</template></span></span>
                            <span class="flex gap-1"><Badge :variant="tone(k.priority)">{{ t(String(k.priority)) }}</Badge><Badge variant="secondary">{{ t(String(k.status)) }}</Badge></span>
                        </button>
                    </CardContent>
                </Card>
                <Card v-if="detail">
                    <CardHeader><CardTitle class="text-base">{{ detail.ticket.ticket_no }} — {{ detail.ticket.subject }}</CardTitle></CardHeader>
                    <CardContent class="space-y-3 text-sm">
                        <p class="whitespace-pre-line">{{ detail.ticket.body }}</p>
                        <div v-for="c in detail.comments" :key="c.id" class="rounded-md border p-2">{{ c.body }}<div class="text-xs text-muted-foreground">{{ c.created_at }}</div></div>
                        <template v-if="detail.ticket.status !== 'closed'">
                            <form class="flex gap-2" @submit.prevent="addNote(detail.ticket.id)"><Input v-model="note.body" :placeholder="t('Add a note')" /><Button size="sm" variant="outline">{{ t('Add') }}</Button></form>
                            <div class="flex gap-2"><Button size="sm" variant="outline" @click="act('admin.tickets.assign', detail.ticket.id)">{{ t('Take it') }}</Button><Button size="sm" @click="act('admin.tickets.close', detail.ticket.id)">{{ t('Close') }}</Button></div>
                        </template>
                    </CardContent>
                </Card>
            </div>
        </div>
    </AppLayout>
</template>
