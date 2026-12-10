<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import ContactQr from '@/components/ContactQr.vue';
import ResellerLayout from '@/layouts/ResellerLayout.vue';
import { useI18n } from '@/lib/i18n';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Ticket { id: number; ticket_no: string; subject: string; reason: string | null; priority: string; status: string; zone: string | null; customer: string; customer_code: string; created_at: string }
interface Detail { ticket: Ticket & { body: string | null; customer_address: string | null }; comments: { id: number; body: string; created_at: string }[] }
defineProps<{ tickets: Ticket[]; detail: Detail | null; doneToday: number }>();

const { t } = useI18n();
const page = usePage();
const flash = computed(() => page.props.flash as string | null);
const errors = computed(() => page.props.errors as Record<string, string>);
const note = useForm({ body: '' });
const open = (id: number) => router.get(route('technician.home'), { open: id }, { preserveScroll: true });
const act = (name: string, id: number) => router.post(route(name, { ticket: id }), {}, { preserveScroll: true });
const addNote = (id: number) => note.post(route('technician.comment', { ticket: id }), { preserveScroll: true, onSuccess: () => note.reset() });
</script>

<template>
    <Head :title="t('My tickets')" />
    <ResellerLayout :title="t('My tickets')" :subtitle="t('Today finished') + ': ' + doneToday">
        <div class="mx-auto max-w-xl space-y-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />

            <div v-if="detail" class="space-y-3 rounded-lg border p-4 text-sm">
                <div class="flex items-start justify-between gap-2">
                    <p class="font-medium">{{ detail.ticket.ticket_no }} — {{ detail.ticket.subject }}</p>
                    <Button size="sm" variant="ghost" @click="router.get(route('technician.home'))">{{ t('Back') }}</Button>
                </div>
                <p class="text-muted-foreground">{{ detail.ticket.customer }} ({{ detail.ticket.customer_code }})<br /><span v-if="detail.ticket.customer_address">{{ detail.ticket.customer_address }}<br /></span>{{ detail.ticket.zone }} · {{ detail.ticket.reason }}</p>
                <p class="whitespace-pre-line">{{ detail.ticket.body }}</p>
                <ContactQr :url="route('technician.contact', { ticket: detail.ticket.id })" />
                <div v-for="c in detail.comments" :key="c.id" class="rounded-md border p-2">{{ c.body }}<div class="text-xs text-muted-foreground">{{ c.created_at }}</div></div>
                <template v-if="detail.ticket.status !== 'closed'">
                    <form class="flex gap-2" @submit.prevent="addNote(detail.ticket.id)"><Input v-model="note.body" :placeholder="t('Add a note')" /><Button size="sm" variant="outline">{{ t('Add') }}</Button></form>
                    <div class="flex gap-2">
                        <Button v-if="detail.ticket.status === 'assigned'" class="flex-1" variant="outline" @click="act('technician.start', detail.ticket.id)">{{ t('I am on it') }}</Button>
                        <Button class="flex-1" @click="act('technician.close', detail.ticket.id)">{{ t('Close') }}</Button>
                    </div>
                </template>
            </div>

            <template v-else>
                <p v-if="!tickets.length" class="rounded-md border p-4 text-sm text-muted-foreground">{{ t('Nothing assigned to you.') }}</p>
                <button v-for="k in tickets" :key="k.id" class="flex w-full items-start justify-between gap-2 rounded-lg border p-3 text-left text-sm" @click="open(k.id)">
                    <span><span class="font-mono text-xs text-muted-foreground">{{ k.ticket_no }}</span> {{ k.subject }}<br /><span class="text-xs text-muted-foreground">{{ k.customer }} · {{ k.zone }} · {{ k.reason }}</span></span>
                    <span class="flex flex-col items-end gap-1"><Badge :variant="k.priority === 'high' ? 'destructive' : 'secondary'">{{ t(k.priority) }}</Badge><Badge variant="secondary">{{ t(k.status) }}</Badge></span>
                </button>
            </template>
        </div>
    </ResellerLayout>
</template>
