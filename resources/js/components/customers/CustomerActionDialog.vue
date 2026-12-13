<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useI18n } from '@/lib/i18n';
import { uuid } from '@/lib/uuid';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import type { CustomerRow, RowAction } from './types';

interface Account { id: number; code: string; name: string; kind: string }
interface Pkg { id: number; name: string; price_minor: number }

const props = defineProps<{
    row: CustomerRow | null;
    action: RowAction | null;
    accounts: Account[];
    packages: Pkg[];
    ticket: { categories: string[]; priorities: string[]; reasons: { code: string; name: string }[] } | null;
    tellerOpen: boolean;
}>();
const emit = defineEmits<{ close: [] }>();

const { t, n } = useI18n();
const taka = (minor: number) => `৳${n(Math.round(minor / 100).toLocaleString('en-IN'))}`;
const open = computed({ get: () => props.row !== null && props.action !== null, set: (v) => !v && emit('close') });
const line = computed(() => props.row?.connection ?? null);
const inDays = (d: number) => {
    const x = new Date();
    x.setDate(x.getDate() + d);
    return x.toISOString().slice(0, 10);
};
const sel = 'h-10 w-full rounded-md border bg-background px-3 text-sm';

const titles: Record<RowAction, string> = {
    pay: 'Take payment', promise: 'Promise to pay', block: 'Block line', unblock: 'Unblock line', pause: 'Pause line', resume: 'Resume line',
    sync: 'Reconnect on router', recharge: 'Recharge from wallet', package: 'Change package', ticket: 'Log a complaint', status: 'Customer status',
};
// a refused action keeps the dialog open with the reason; a done one closes it and the list reloads
const done = { preserveScroll: true, preserveState: 'errors' as const, onSuccess: () => emit('close') };
const page = usePage();
const serverError = computed(() => {
    const e = page.props.errors as Record<string, string>;
    return e.user || e.permission || (e.step_up ? t('Please confirm your password to continue.') : '');
});

// ---- payment ----------------------------------------------------------------------------------------
const methods = ['cash', 'bkash', 'nagad', 'rocket', 'bank'];
const pay = useForm({ customer_code: '', amount: '', method: 'cash', money_account_id: '' as number | '', trx_id: '', connection_id: '' as number | '', token: '' });
// the account follows the method: cash goes to a cash drawer, bKash to a bKash number…
const accountsFor = computed(() => {
    const kind = pay.method === 'cash' ? 'cash_drawer' : pay.method;
    const match = props.accounts.filter((a) => a.kind === kind);
    return match.length ? match : props.accounts;
});
watch(() => pay.method, () => (pay.money_account_id = accountsFor.value[0]?.id ?? ''));

// ---- service ----------------------------------------------------------------------------------------
const promise = useForm({ until: '', note: '' });
const block = useForm({ reason: '', level: 'disabled', until: '' });
const pause = useForm({ until: '', note: '' });
const status = useForm({ status: 'active', reason: '' });
const ticketForm = useForm({ customer_code: '', subject: '', body: '', category: 'no_internet', priority: 'normal', reason: '' });

const pkg = reactive({ id: 0 as number, mode: 'immediate', quote: null as null | { adjustment_minor: number; effective_on: string; note: string }, error: '', busy: false });
const getQuote = async () => {
    if (!line.value) return;
    pkg.error = '';
    pkg.quote = null;
    pkg.busy = true;
    const url = route('admin.connections.package-quote', { connection: line.value.id }) + `?package_id=${pkg.id}&mode=${pkg.mode}`;
    const r = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
    pkg.busy = false;
    if (r.ok) pkg.quote = await r.json();
    else pkg.error = (await r.json().catch(() => ({ message: t('Not allowed.') }))).message ?? t('Not allowed.');
};

const confirmBusy = ref(false);

// every time the dialog opens, start from sensible values for that customer
watch(
    () => [props.row?.id, props.action],
    () => {
        const r = props.row;
        if (!r) return;
        pay.reset();
        pay.clearErrors();
        pay.customer_code = r.code;
        pay.amount = r.owed_minor > 0 ? String(Math.ceil(r.owed_minor / 100)) : '';
        pay.connection_id = r.connection?.id ?? '';
        pay.token = uuid();
        pay.money_account_id = accountsFor.value[0]?.id ?? '';
        promise.reset();
        promise.clearErrors();
        promise.until = inDays(3);
        block.reset();
        block.clearErrors();
        pause.reset();
        pause.clearErrors();
        pause.until = inDays(30);
        status.reset();
        status.clearErrors();
        status.status = r.status === 'active' ? 'blocked' : 'active';
        ticketForm.reset();
        ticketForm.clearErrors();
        ticketForm.customer_code = r.code;
        ticketForm.reason = props.ticket?.reasons[0]?.code ?? '';
        ticketForm.subject = t('Line problem');
        pkg.id = r.connection?.package_id ?? props.packages[0]?.id ?? 0;
        pkg.mode = 'immediate';
        pkg.quote = null;
        pkg.error = '';
        confirmBusy.value = false;
    },
    { immediate: true },
);

const submit = () => {
    const c = line.value?.id;
    switch (props.action) {
        case 'pay':
            return pay.post(route('admin.payments.receive'), done);
        case 'promise':
            return c && promise.post(route('admin.connections.promise', { connection: c }), done);
        case 'block':
            return c && block.post(route('admin.connections.block', { connection: c }), done);
        case 'pause':
            return c && pause.post(route('admin.connections.pause', { connection: c }), done);
        case 'status':
            return props.row && status.patch(route('customers.status', { customer: props.row.id }), done);
        case 'ticket':
            return ticketForm.post(route('admin.tickets.store'));
        case 'package':
            return c && router.post(route('admin.connections.package', { connection: c }), { package_id: pkg.id, mode: pkg.mode }, done);
        default: {
            // one-click actions that only need a yes
            const name = { unblock: 'admin.connections.unblock', resume: 'admin.connections.resume', sync: 'admin.connections.force-sync', recharge: 'admin.connections.recharge' }[
                props.action as 'unblock' | 'resume' | 'sync' | 'recharge'
            ];
            if (!c || !name) return;
            confirmBusy.value = true;
            router.post(route(name, { connection: c }), {}, { ...done, onFinish: () => (confirmBusy.value = false) });
        }
    }
};

const confirmText: Partial<Record<RowAction, string>> = {
    unblock: 'The staff block is removed. If nothing else holds the line back, it comes back on.',
    resume: 'The pause ends now and the line comes back on.',
    sync: 'The router gets this line again exactly as the system has it. Use it when the customer says the line is off but it shows active here.',
    recharge: 'Money in the wallet pays for the next period now, and the expiry date moves forward.',
};
const busy = computed(() => pay.processing || promise.processing || block.processing || pause.processing || status.processing || ticketForm.processing || confirmBusy.value);
const primaryLabel = computed(() => {
    if (props.action === 'pay') return pay.amount ? t('Take :amount', { amount: `৳${pay.amount}` }) : t('Take payment');
    if (props.action === 'block') return t('Block');
    if (props.action === 'ticket') return t('Open ticket');
    if (props.action === 'package') return t('Confirm');
    // one-click actions: the button says what will happen
    if (props.action && confirmText[props.action]) return t(titles[props.action]);
    return t('Save');
});
const danger = computed(() => props.action === 'block' || (props.action === 'status' && status.status !== 'active'));
const canSubmit = computed(() => (props.action === 'package' ? pkg.quote !== null : true));
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent v-if="row && action" class="max-h-[92svh] overflow-y-auto sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>{{ t(titles[action]) }}</DialogTitle>
                <DialogDescription>
                    <span class="font-medium text-foreground">{{ row.name }}</span> · <span class="font-mono">{{ row.code }}</span>
                    <template v-if="line"> · {{ line.package }}<template v-if="line.pppoe_username"> · <span class="font-mono">{{ line.pppoe_username }}</span></template></template>
                </DialogDescription>
            </DialogHeader>

            <p v-if="serverError" role="alert" class="rounded-lg bg-danger-soft p-3 text-sm text-destructive">{{ serverError }}</p>
            <form id="row-action" class="grid gap-4" @submit.prevent="submit">
                <!-- payment: amount first (already the due), then how it came -->
                <template v-if="action === 'pay'">
                    <div v-if="row.owed_minor > 0 || row.wallet_minor > 0" class="grid grid-cols-2 gap-2 text-sm">
                        <div class="rounded-lg bg-warning-soft p-3"><p class="text-xs text-muted-foreground">{{ t('Due') }}</p><p class="font-semibold text-warning">{{ taka(row.owed_minor) }}</p></div>
                        <div class="rounded-lg bg-muted p-3"><p class="text-xs text-muted-foreground">{{ t('Wallet') }}</p><p class="font-semibold">{{ taka(row.wallet_minor) }}</p></div>
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="pay-amount">{{ t('Amount (taka)') }}</Label>
                        <Input id="pay-amount" v-model="pay.amount" inputmode="decimal" class="h-12 text-lg font-semibold" autofocus />
                        <div v-if="row.owed_minor > 0" class="flex flex-wrap gap-2">
                            <button type="button" class="rounded-full border px-3 py-1 text-xs hover:bg-muted" @click="pay.amount = String(Math.ceil(row.owed_minor / 100))">{{ t('Full due') }} {{ taka(row.owed_minor) }}</button>
                        </div>
                        <InputError :message="pay.errors.amount" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label>{{ t('Method') }}</Label>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="m in methods"
                                :key="m"
                                type="button"
                                class="rounded-lg border px-3 py-2 text-sm font-medium transition"
                                :class="pay.method === m ? 'border-primary bg-primary/10 text-primary' : 'hover:bg-muted'"
                                @click="pay.method = m"
                            >
                                {{ t(m) }}
                            </button>
                        </div>
                    </div>
                    <p v-if="pay.method === 'cash' && !tellerOpen" class="rounded-lg bg-warning-soft p-3 text-sm text-warning">
                        {{ t('Cash at the counter needs your counter session to be open.') }}
                        <Link :href="route('admin.payments')" class="font-semibold underline">{{ t('Open counter session') }}</Link>
                        <span class="block text-xs">{{ t('Or pick bKash, Nagad or bank above.') }}</span>
                    </p>
                    <div class="grid gap-1.5">
                        <Label for="pay-account">{{ t('Into which account') }}</Label>
                        <select id="pay-account" v-model="pay.money_account_id" :class="sel">
                            <option v-for="a in accountsFor" :key="a.id" :value="a.id">{{ a.name }}</option>
                        </select>
                        <InputError :message="pay.errors.money_account_id" />
                    </div>
                    <div v-if="pay.method !== 'cash'" class="grid gap-1.5">
                        <Label for="pay-trx">{{ t('Transaction ID (mobile banking)') }}</Label>
                        <Input id="pay-trx" v-model="pay.trx_id" class="font-mono" />
                        <InputError :message="pay.errors.trx_id" />
                    </div>
                </template>

                <template v-else-if="action === 'promise'">
                    <p class="text-sm text-muted-foreground">{{ t('The line stays on until this date even if the bill is unpaid.') }}</p>
                    <div class="flex flex-wrap gap-2">
                        <button v-for="d in [1, 3, 7]" :key="d" type="button" class="rounded-full border px-3 py-1 text-xs hover:bg-muted" :class="promise.until === inDays(d) ? 'border-primary text-primary' : ''" @click="promise.until = inDays(d)">
                            {{ t(':days days', { days: n(d) }) }}
                        </button>
                    </div>
                    <div class="grid gap-1.5"><Label>{{ t('Pay by') }}</Label><Input v-model="promise.until" type="date" /><InputError :message="promise.errors.until" /></div>
                    <div class="grid gap-1.5"><Label>{{ t('Note') }}</Label><Input v-model="promise.note" /></div>
                </template>

                <template v-else-if="action === 'block'">
                    <div class="grid grid-cols-2 gap-2">
                        <button
                            v-for="l in ['disabled', 'restricted']"
                            :key="l"
                            type="button"
                            class="rounded-lg border p-3 text-left text-sm transition"
                            :class="block.level === l ? 'border-destructive bg-danger-soft' : 'hover:bg-muted'"
                            @click="block.level = l"
                        >
                            <span class="block font-semibold">{{ t(l === 'disabled' ? 'Disabled' : 'Restricted') }}</span>
                            <span class="text-xs text-muted-foreground">{{ l === 'disabled' ? t('No internet at all') : t('Slow speed only') }}</span>
                        </button>
                    </div>
                    <div class="grid gap-1.5"><Label>{{ t('Reason') }}</Label><Input v-model="block.reason" /><InputError :message="block.errors.reason" /></div>
                    <div class="grid gap-1.5"><Label>{{ t('Until (optional)') }}</Label><Input v-model="block.until" type="date" /></div>
                </template>

                <template v-else-if="action === 'pause'">
                    <div class="grid gap-1.5"><Label>{{ t('Pause until') }}</Label><Input v-model="pause.until" type="date" /><InputError :message="pause.errors.until" /></div>
                    <div class="grid gap-1.5"><Label>{{ t('Note') }}</Label><Input v-model="pause.note" /></div>
                </template>

                <template v-else-if="action === 'status'">
                    <div class="grid gap-1.5">
                        <Label>{{ t('Status') }}</Label>
                        <select v-model="status.status" :class="sel">
                            <option v-for="s in ['new', 'active', 'left', 'blocked']" :key="s" :value="s" :disabled="s === row.status">{{ t(s) }}</option>
                        </select>
                        <InputError :message="status.errors.status" />
                    </div>
                    <div class="grid gap-1.5"><Label>{{ t('Reason') }}</Label><Input v-model="status.reason" /></div>
                </template>

                <template v-else-if="action === 'ticket' && props.ticket">
                    <div class="grid gap-1.5">
                        <Label>{{ t('Problem') }}</Label>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="c in props.ticket.categories"
                                :key="c"
                                type="button"
                                class="rounded-lg border px-3 py-1.5 text-sm transition"
                                :class="ticketForm.category === c ? 'border-primary bg-primary/10 text-primary' : 'hover:bg-muted'"
                                @click="ticketForm.category = c"
                            >
                                {{ t(c) }}
                            </button>
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div class="grid gap-1.5">
                            <Label>{{ t('Reason') }}</Label>
                            <select v-model="ticketForm.reason" :class="sel"><option v-for="r in props.ticket.reasons" :key="r.code" :value="r.code">{{ r.name }}</option></select>
                            <InputError :message="ticketForm.errors.reason" />
                        </div>
                        <div class="grid gap-1.5">
                            <Label>{{ t('Priority') }}</Label>
                            <select v-model="ticketForm.priority" :class="sel"><option v-for="p in props.ticket.priorities" :key="p" :value="p">{{ t(p) }}</option></select>
                        </div>
                    </div>
                    <div class="grid gap-1.5"><Label>{{ t('Subject') }}</Label><Input v-model="ticketForm.subject" /><InputError :message="ticketForm.errors.subject" /></div>
                    <div class="grid gap-1.5">
                        <Label>{{ t('Details') }}</Label>
                        <textarea v-model="ticketForm.body" rows="3" class="rounded-md border bg-background px-3 py-2 text-sm" />
                    </div>
                </template>

                <template v-else-if="action === 'package'">
                    <div class="grid gap-1.5">
                        <Label>{{ t('New package') }}</Label>
                        <select v-model="pkg.id" :class="sel" @change="pkg.quote = null">
                            <option v-for="p in packages" :key="p.id" :value="p.id">{{ p.name }} — {{ taka(p.price_minor) }}</option>
                        </select>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <button
                            v-for="m in ['immediate', 'next_cycle']"
                            :key="m"
                            type="button"
                            class="rounded-lg border p-2.5 text-sm font-medium transition"
                            :class="pkg.mode === m ? 'border-primary bg-primary/10 text-primary' : 'hover:bg-muted'"
                            @click="pkg.mode = m; pkg.quote = null"
                        >
                            {{ m === 'immediate' ? t('Now') : t('From next period') }}
                        </button>
                    </div>
                    <Button type="button" variant="outline" :disabled="pkg.busy" @click="getQuote">{{ t('Preview') }}</Button>
                    <p v-if="pkg.error" class="text-sm text-destructive">{{ pkg.error }}</p>
                    <p v-if="pkg.quote" class="rounded-lg bg-muted p-3 text-sm">
                        {{ pkg.quote.note }} <template v-if="pkg.quote.adjustment_minor">{{ t('Charge') }}: <b>{{ taka(pkg.quote.adjustment_minor) }}</b>.</template>
                        {{ t('Starts') }} {{ pkg.quote.effective_on }}.
                    </p>
                </template>

                <p v-else-if="confirmText[action]" class="rounded-lg bg-muted p-3 text-sm">{{ t(confirmText[action] ?? '') }}</p>
            </form>

            <DialogFooter class="gap-2 sm:gap-0">
                <Button variant="outline" type="button" @click="emit('close')">{{ t('Cancel') }}</Button>
                <Button form="row-action" type="submit" :variant="danger ? 'destructive' : 'default'" :disabled="busy || !canSubmit">{{ primaryLabel }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
