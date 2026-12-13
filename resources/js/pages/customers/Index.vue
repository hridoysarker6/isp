<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import CustomerActionDialog from '@/components/customers/CustomerActionDialog.vue';
import type { CustomerRow, RowAction } from '@/components/customers/types';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import {
    Ban,
    CalendarClock,
    CircleCheck,
    CirclePause,
    Copy,
    Eye,
    Hourglass,
    LifeBuoy,
    MessageCircle,
    MoreHorizontal,
    Package as PackageIcon,
    Phone,
    PlayCircle,
    RefreshCw,
    ShieldOff,
    UserCog,
    Wallet,
    Wifi,
    X,
    Zap,
    type LucideIcon,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

interface Pop { id: number; name: string }
interface Zone { id: number; name: string; pops: Pop[] }
interface Branch { id: number; name: string; zones: Zone[] }
interface Pkg { id: number; name: string; price_minor: number; type: string }
const props = defineProps<{
    customers: CustomerRow[]; next: number | null; accounts: { id: number; code: string; name: string; kind: string }[];
    ticket: { categories: string[]; priorities: string[]; reasons: { code: string; name: string }[] } | null; tellerOpen: boolean; filters: { q: string; status: string; zone: number; package: number; card: string }; tree: Branch[]; packages: Pkg[]; summary: Record<string, number>;
}>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Customers'), href: '/customers' }];

const q = ref(props.filters.q);
const status = ref(props.filters.status);
const zoneId = ref(props.filters.zone || '');
const packageId = ref(props.filters.package || '');
const card = ref(props.filters.card);
const allZones = computed(() => props.tree.flatMap((b) => b.zones));
const query = () => ({ q: q.value || undefined, status: status.value || undefined, zone: zoneId.value || undefined, package: packageId.value || undefined, card: card.value || undefined });
const search = () => router.get(route('customers.index'), query(), { preserveState: true, replace: true });
const pick = (c: string) => {
    card.value = card.value === c ? '' : c;
    status.value = '';
    search();
};
const cards = [
    ['total', 'Total', ''], ['active', 'Active', 'active'], ['expired', 'Expired', 'expired'], ['expire_today', 'Expires today', 'expire_today'], ['expire_3', 'Within 3 days', 'expire_3'],
    ['expire_7', 'Within 7 days', 'expire_7'], ['suspended', 'Suspended', 'suspended'], ['new_month', 'New this month', 'new_month'],
];

// "?new=1" (the dashboard's "New customer" button) opens the form straight away
const open = ref(typeof window !== 'undefined' && new URLSearchParams(window.location.search).has('new'));
const form = useForm({
    name: '', phone: '', address: '', area: '', branch_id: '' as number | '', zone_id: '' as number | '', pop_id: '' as number | '',
    package_id: '' as number | '', pppoe_username: '', pppoe_password: '',
});
const zones = computed(() => props.tree.find((b) => b.id === form.branch_id)?.zones ?? []);
const pops = computed(() => zones.value.find((z) => z.id === form.zone_id)?.pops ?? []);
const submit = () => form.post(route('customers.store'));
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';
const tone = (s: string) => (s === 'active' ? 'default' : s === 'blocked' ? 'destructive' : 'secondary');

// ---- row actions: everything a desk person does for one customer, one or two clicks away --------------
const perms = computed(() => (page.props.permissions as string[] | undefined) ?? []);
const can = (p: string) => perms.value.includes(p);
const taka = (minor: number) => `৳${n(Math.round(minor / 100).toLocaleString('en-IN'))}`;
const canPay = computed(() => props.accounts.length > 0 && (can('payments.receive.cash') || can('payments.receive.digital_manual')));

const active = ref<{ row: CustomerRow; action: RowAction } | null>(null);
const act = (row: CustomerRow, action: RowAction) => (active.value = { row, action });

// Dhaka calendar day, so "expires today" matches what the office sees
const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Dhaka' }).format(new Date());
const daysLeft = (d: string | null) => (d ? Math.round((Date.parse(d) - Date.parse(today)) / 86_400_000) : null);

type Tone = 'success' | 'warning' | 'danger' | 'info' | 'neutral';
const toneClass: Record<Tone, string> = {
    success: 'bg-success-soft text-success',
    warning: 'bg-warning-soft text-warning',
    danger: 'bg-danger-soft text-destructive',
    info: 'bg-info-soft text-info',
    neutral: 'bg-muted text-muted-foreground',
};
// the line's state in words, the colour always with an icon and a label (docs/05 §৩.২)
const lineState = (r: CustomerRow): { label: string; tone: Tone; icon: LucideIcon } => {
    const c = r.connection;
    if (!c) return { label: t('No line'), tone: 'neutral', icon: Wifi };
    if (c.status === 'terminated') return { label: t('terminated'), tone: 'neutral', icon: X };
    if (c.status === 'pending') return { label: t('pending'), tone: 'info', icon: Hourglass };
    if (c.status === 'paused') return { label: t('Paused'), tone: 'neutral', icon: CirclePause };
    if (c.blocked) return { label: t('Blocked by staff'), tone: 'danger', icon: Ban };
    if (c.service_level !== 'full') return { label: t(c.service_level === 'restricted' ? 'Restricted' : 'Disabled'), tone: 'danger', icon: ShieldOff };
    const left = daysLeft(c.expires_on);
    if (left !== null && left < 0) return { label: t('Expired'), tone: 'danger', icon: CalendarClock };
    if (c.promise_until) return { label: t('Promise'), tone: 'warning', icon: Hourglass };
    return { label: t('Active'), tone: 'success', icon: CircleCheck };
};
const expiryText = (r: CustomerRow) => {
    const left = daysLeft(r.connection?.expires_on ?? null);
    if (left === null) return null;
    if (left < 0) return { text: t(':days days ago', { days: n(-left) }), tone: 'danger' as Tone };
    if (left === 0) return { text: t('Expires today'), tone: 'danger' as Tone };
    return { text: t(':days days left', { days: n(left) }), tone: (left <= 3 ? 'warning' : 'neutral') as Tone };
};

// what the "…" menu offers for this row; only what this person may do and what makes sense for the line now
interface MenuItem { label: string; icon: LucideIcon; run: () => void; danger?: boolean }
const menu = (r: CustomerRow): { title: string; items: MenuItem[] }[] => {
    const c = r.connection;
    const live = c !== null && c.status !== 'terminated';
    const money: MenuItem[] = [];
    if (canPay.value) money.push({ label: t('Take payment'), icon: Wallet, run: () => act(r, 'pay') });
    if (live && can('recharge.apply') && r.wallet_minor > 0 && c.billing_type === 'recharge') money.push({ label: t('Recharge from wallet'), icon: Zap, run: () => act(r, 'recharge') });
    if (live && can('service.promise')) money.push({ label: t('Promise to pay'), icon: Hourglass, run: () => act(r, 'promise') });

    const line: MenuItem[] = [];
    if (live && can('service.force_sync')) line.push({ label: t('Reconnect on router'), icon: RefreshCw, run: () => act(r, 'sync') });
    if (live && c.blocked && can('service.unblock')) line.push({ label: t('Unblock line'), icon: PlayCircle, run: () => act(r, 'unblock') });
    if (live && !c.blocked && can('service.hold.manual')) line.push({ label: t('Block line'), icon: Ban, run: () => act(r, 'block'), danger: true });
    if (live && c.status === 'paused' && can('service.pause')) line.push({ label: t('Resume line'), icon: PlayCircle, run: () => act(r, 'resume') });
    if (live && c.status === 'active' && can('service.pause')) line.push({ label: t('Pause line'), icon: CirclePause, run: () => act(r, 'pause') });
    if (live && can('connections.change_package')) line.push({ label: t('Change package'), icon: PackageIcon, run: () => act(r, 'package') });

    const help: MenuItem[] = [];
    if (props.ticket) help.push({ label: t('Log a complaint'), icon: LifeBuoy, run: () => act(r, 'ticket') });
    if (c?.pppoe_username) help.push({ label: t('Copy PPPoE username'), icon: Copy, run: () => copy(c.pppoe_username ?? '') });
    if (!r.phone_masked) help.push({ label: t('Copy mobile number'), icon: Copy, run: () => copy(r.phone) });

    const more: MenuItem[] = [{ label: t('Open profile'), icon: Eye, run: () => router.visit(route('customers.show', { customer: r.id })) }];
    if (c) more.push({ label: t('Line details'), icon: Wifi, run: () => router.visit(route('customers.connections.show', { customer: r.id, connection: c.id })) });
    if (can('customers.edit')) more.push({ label: t('Customer status'), icon: UserCog, run: () => act(r, 'status') });

    return [
        { title: t('Money'), items: money },
        { title: t('Line'), items: line },
        { title: t('Help'), items: help },
        { title: t('Customer'), items: more },
    ].filter((g) => g.items.length > 0);
};

// ---- phone: call, WhatsApp, copy straight from the list ------------------------------------------------
const digits = (p: string) => p.replace(/[^0-9+]/g, '');
const tel = (p: string) => `tel:${digits(p)}`;
const wa = (p: string) => {
    const d = p.replace(/\D/g, '');
    return `https://wa.me/${d.startsWith('0') ? `88${d}` : d}`;
};
// a part-hidden number is asked for (and the look-up logged) only when the person presses call
const reveal = async (r: CustomerRow, kind: 'tel' | 'whatsapp') => {
    const res = await fetch(route('customers.contact', { customer: r.id }), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
    if (!res.ok) return notify(t('You may not see this number.'), true);
    const links = (await res.json()) as { tel?: string; whatsapp?: string };
    const url = kind === 'tel' ? links.tel : links.whatsapp;
    if (url) window.open(url, kind === 'tel' ? '_self' : '_blank', 'noopener');
};

// ---- small notices (copied, saved, refused) -------------------------------------------------------------
const toast = ref<{ text: string; error: boolean } | null>(null);
let toastTimer: ReturnType<typeof setTimeout> | undefined;
const notify = (text: string, error = false) => {
    toast.value = { text, error };
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => (toast.value = null), 4000);
};
onBeforeUnmount(() => clearTimeout(toastTimer));
const copy = async (text: string) => {
    try {
        await navigator.clipboard.writeText(text);
        notify(t('Copied: :text', { text }));
    } catch {
        notify(text);
    }
};
// the server's "done" message after an action, and its refusal when the dialog is closed
watch(
    () => page.props.flash as string | null | undefined,
    (f) => f && notify(f),
    { immediate: true },
);
watch(
    () => errors.value.user,
    (e) => e && !active.value && notify(e, true),
);
const initials = (name: string) =>
    name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w.charAt(0))
        .join('')
        .toUpperCase();
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Customers')" />
        <div class="mx-auto w-full max-w-7xl space-y-5 p-4 md:p-6">
            <p v-if="errors.step_up" class="rounded-md border p-3 text-sm">
                {{ t('Exporting needs a fresh password check. Confirm your password on the Staff page, then try again.') }}
            </p>
            <div class="grid grid-cols-2 gap-2 md:grid-cols-4 xl:grid-cols-8">
                <button v-for="[key, label, value] in cards" :key="key" type="button" class="rounded-lg border p-3 text-left hover:bg-muted/50" :class="card === value && (value !== '' || !card) ? 'border-primary bg-muted/50' : ''" @click="pick(value)">
                    <p class="text-xs text-muted-foreground">{{ t(label) }}</p>
                    <p class="text-xl font-semibold">{{ n(summary[key] ?? 0) }}</p>
                </button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <form class="flex flex-1 flex-wrap gap-2" @submit.prevent="search">
                    <Input v-model="q" class="max-w-sm" :placeholder="t('Name, phone, ID or PPPoE username')" />
                    <select v-model="status" :class="sel" @change="search">
                        <option value="">{{ t('All statuses') }}</option>
                        <option v-for="s in ['new', 'active', 'left', 'blocked']" :key="s" :value="s">{{ t(s) }}</option>
                    </select>
                    <select v-model="zoneId" :class="sel" @change="search"><option value="">{{ t('All areas') }}</option><option v-for="z in allZones" :key="z.id" :value="z.id">{{ z.name }}</option></select>
                    <select v-model="packageId" :class="sel" @change="search"><option value="">{{ t('All packages') }}</option><option v-for="p in packages" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                    <Button type="submit" variant="outline">{{ t('Search') }}</Button>
                </form>
                <a :href="route('customers.export')" class="text-sm underline">{{ t('Export all (CSV)') }}</a>
                <Button @click="open = !open">{{ t('Add customer') }}</Button>
            </div>

            <Card v-if="open">
                <CardHeader><CardTitle class="text-base">{{ t('New customer') }}</CardTitle></CardHeader>
                <CardContent>
                    <InputError :message="errors.permission || errors.user" />
                    <form class="grid gap-4 md:grid-cols-3" @submit.prevent="submit">
                        <div class="grid gap-1"><Label>{{ t('Name') }}</Label><Input v-model="form.name" /><InputError :message="form.errors.name" /></div>
                        <div class="grid gap-1"><Label>{{ t('Phone') }}</Label><Input v-model="form.phone" placeholder="01XXXXXXXXX" /><InputError :message="form.errors.phone" /></div>
                        <div class="grid gap-1"><Label>{{ t('Area') }}</Label><Input v-model="form.area" /></div>
                        <div class="grid gap-1 md:col-span-3"><Label>{{ t('Address') }}</Label><Input v-model="form.address" /></div>
                        <div class="grid gap-1">
                            <Label>{{ t('Branch') }}</Label>
                            <select v-model="form.branch_id" :class="sel" @change="form.zone_id = ''; form.pop_id = ''"><option value="">—</option><option v-for="b in tree" :key="b.id" :value="b.id">{{ b.name }}</option></select>
                        </div>
                        <div class="grid gap-1">
                            <Label>{{ t('Zone') }}</Label>
                            <select v-model="form.zone_id" :class="sel" :disabled="!zones.length" @change="form.pop_id = ''"><option value="">—</option><option v-for="z in zones" :key="z.id" :value="z.id">{{ z.name }}</option></select>
                        </div>
                        <div class="grid gap-1">
                            <Label>POP</Label>
                            <select v-model="form.pop_id" :class="sel" :disabled="!pops.length"><option value="">—</option><option v-for="p in pops" :key="p.id" :value="p.id">{{ p.name }}</option></select>
                        </div>
                        <div class="grid gap-1">
                            <Label>{{ t('Package') }}</Label>
                            <select v-model="form.package_id" :class="sel"><option value="">{{ t('Add later') }}</option><option v-for="p in packages" :key="p.id" :value="p.id">{{ p.name }} — ৳{{ n(p.price_minor / 100) }}</option></select>
                            <InputError :message="form.errors.package_id" />
                        </div>
                        <div class="grid gap-1"><Label>PPPoE {{ t('username') }}</Label><Input v-model="form.pppoe_username" :disabled="!form.package_id" /><InputError :message="form.errors.pppoe_username" /></div>
                        <div class="grid gap-1"><Label>PPPoE {{ t('password') }}</Label><Input v-model="form.pppoe_password" :disabled="!form.package_id" /></div>
                        <div class="md:col-span-3"><Button :disabled="form.processing">{{ t('Create') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <div class="overflow-hidden rounded-xl border bg-card shadow-sm">
                <p v-if="!customers.length" class="p-6 text-center text-sm text-muted-foreground">{{ t('No customers found.') }}</p>

                <!-- desktop: one row per customer, the usual jobs as buttons on the right -->
                <table v-else class="hidden w-full text-sm xl:table">
                    <thead class="border-b bg-muted/50 text-left text-xs font-medium text-muted-foreground">
                        <tr>
                            <th class="px-4 py-2.5">{{ t('Customer') }}</th>
                            <th class="px-4 py-2.5">{{ t('Mobile') }}</th>
                            <th class="px-4 py-2.5">{{ t('Line') }}</th>
                            <th class="px-4 py-2.5">{{ t('Expiry') }}</th>
                            <th class="px-4 py-2.5 text-right">{{ t('Due') }}</th>
                            <th class="px-4 py-2.5 text-right">{{ t('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="c in customers" :key="c.id" class="group transition-colors hover:bg-muted/40">
                            <td class="px-4 py-3">
                                <Link :href="route('customers.show', { customer: c.id })" class="flex items-center gap-3">
                                    <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-semibold text-primary">{{ initials(c.name) }}</span>
                                    <span class="min-w-0">
                                        <span class="block truncate font-medium group-hover:text-primary">{{ c.name }}</span>
                                        <span class="block text-xs text-muted-foreground"><span class="font-mono">{{ c.code }}</span><template v-if="c.area"> · {{ c.area }}</template></span>
                                    </span>
                                </Link>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex items-center gap-1">
                                    <span class="mr-1 font-mono tabular-nums">{{ c.phone }}</span>
                                    <template v-if="!c.phone_masked">
                                        <a :href="tel(c.phone)" class="rounded-md p-1.5 text-muted-foreground hover:bg-success-soft hover:text-success" :title="t('Call')" :aria-label="t('Call')"><Phone class="size-4" /></a>
                                        <a :href="wa(c.phone)" target="_blank" rel="noopener" class="rounded-md p-1.5 text-muted-foreground hover:bg-success-soft hover:text-success" title="WhatsApp" aria-label="WhatsApp"><MessageCircle class="size-4" /></a>
                                        <button type="button" class="rounded-md p-1.5 text-muted-foreground opacity-0 transition hover:bg-muted hover:text-foreground focus:opacity-100 group-hover:opacity-100" :title="t('Copy')" :aria-label="t('Copy mobile number')" @click="copy(c.phone)"><Copy class="size-3.5" /></button>
                                    </template>
                                    <template v-else-if="can('customers.secret.reveal')">
                                        <button type="button" class="rounded-md p-1.5 text-muted-foreground hover:bg-success-soft hover:text-success" :title="t('Call')" :aria-label="t('Call')" @click="reveal(c, 'tel')"><Phone class="size-4" /></button>
                                        <button type="button" class="rounded-md p-1.5 text-muted-foreground hover:bg-success-soft hover:text-success" title="WhatsApp" aria-label="WhatsApp" @click="reveal(c, 'whatsapp')"><MessageCircle class="size-4" /></button>
                                    </template>
                                </div>
                            </td>
                            <td class="px-4 py-3">
                                <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium" :class="toneClass[lineState(c).tone]">
                                    <component :is="lineState(c).icon" class="size-3" />{{ lineState(c).label }}
                                </span>
                                <span v-if="c.connection" class="mt-1 block text-xs text-muted-foreground">
                                    {{ c.connection.package }}<template v-if="c.connection.pppoe_username"> · <span class="font-mono">{{ c.connection.pppoe_username }}</span></template>
                                    <template v-if="c.connections > 1"> · +{{ n(c.connections - 1) }}</template>
                                </span>
                                <Badge v-else-if="c.status !== 'active'" :variant="tone(c.status)" class="mt-1">{{ t(String(c.status)) }}</Badge>
                            </td>
                            <td class="px-4 py-3">
                                <template v-if="c.connection?.expires_on">
                                    <span class="block tabular-nums">{{ n(c.connection.expires_on) }}</span>
                                    <span v-if="expiryText(c)" class="text-xs" :class="expiryText(c)!.tone === 'neutral' ? 'text-muted-foreground' : toneClass[expiryText(c)!.tone].split(' ')[1]">{{ expiryText(c)!.text }}</span>
                                    <span v-if="c.connection.promise_until" class="block text-xs text-warning">{{ t('Promise to pay by') }} {{ n(c.connection.promise_until) }}</span>
                                </template>
                                <span v-else class="text-muted-foreground">—</span>
                            </td>
                            <td class="px-4 py-3 text-right">
                                <span v-if="c.owed_minor > 0" class="font-semibold tabular-nums text-warning">{{ taka(c.owed_minor) }}</span>
                                <span v-else class="text-muted-foreground">—</span>
                                <span v-if="c.wallet_minor > 0" class="block text-xs text-muted-foreground">{{ t('Wallet') }} {{ taka(c.wallet_minor) }}</span>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex items-center justify-end gap-1.5">
                                    <Button v-if="canPay" size="sm" class="h-8 gap-1.5" @click="act(c, 'pay')"><Wallet class="size-3.5" />{{ t('Payment') }}</Button>
                                    <Button
                                        v-if="c.connection && c.connection.status !== 'terminated' && can('service.force_sync')"
                                        size="icon"
                                        variant="outline"
                                        class="size-8"
                                        :title="t('Reconnect on router')"
                                        :aria-label="t('Reconnect on router')"
                                        @click="act(c, 'sync')"
                                    >
                                        <RefreshCw class="size-3.5" />
                                    </Button>
                                    <Button v-if="props.ticket" size="icon" variant="outline" class="size-8" :title="t('Log a complaint')" :aria-label="t('Log a complaint')" @click="act(c, 'ticket')">
                                        <LifeBuoy class="size-3.5" />
                                    </Button>
                                    <DropdownMenu>
                                        <DropdownMenuTrigger as-child>
                                            <Button size="icon" variant="ghost" class="size-8" :aria-label="t('More actions')"><MoreHorizontal class="size-4" /></Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end" class="max-h-[var(--radix-dropdown-menu-content-available-height)] w-56 overflow-y-auto">
                                            <template v-for="(g, gi) in menu(c)" :key="g.title">
                                                <DropdownMenuSeparator v-if="gi > 0" />
                                                <DropdownMenuLabel class="text-xs font-medium text-muted-foreground">{{ g.title }}</DropdownMenuLabel>
                                                <DropdownMenuItem v-for="i in g.items" :key="i.label" :class="i.danger ? 'text-destructive focus:text-destructive' : ''" @select="i.run()">
                                                    <component :is="i.icon" class="mr-2 size-4" />{{ i.label }}
                                                </DropdownMenuItem>
                                            </template>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>

                <!-- phone and tablet: a card per customer, call / WhatsApp / pay under the thumb -->
                <ul v-if="customers.length" class="grid md:grid-cols-2 xl:hidden">
                    <li v-for="c in customers" :key="c.id" class="space-y-3 border-b p-4 md:odd:border-r">
                        <div class="flex items-start gap-3">
                            <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-primary/10 text-sm font-semibold text-primary">{{ initials(c.name) }}</span>
                            <Link :href="route('customers.show', { customer: c.id })" class="min-w-0 flex-1">
                                <span class="block truncate font-semibold">{{ c.name }}</span>
                                <span class="block text-xs text-muted-foreground"><span class="font-mono">{{ c.code }}</span><template v-if="c.area"> · {{ c.area }}</template></span>
                                <span class="mt-1 block font-mono text-sm tabular-nums">{{ c.phone }}</span>
                            </Link>
                            <div class="text-right">
                                <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium" :class="toneClass[lineState(c).tone]"><component :is="lineState(c).icon" class="size-3" />{{ lineState(c).label }}</span>
                                <span v-if="c.owed_minor > 0" class="mt-1 block text-sm font-semibold text-warning">{{ taka(c.owed_minor) }}</span>
                            </div>
                        </div>
                        <p v-if="c.connection" class="text-xs text-muted-foreground">
                            {{ c.connection.package }}<template v-if="c.connection.pppoe_username"> · <span class="font-mono">{{ c.connection.pppoe_username }}</span></template>
                            <template v-if="expiryText(c)"> · {{ expiryText(c)!.text }}</template>
                        </p>
                        <div class="flex gap-2">
                            <Button v-if="props.ticket" variant="outline" size="icon" class="size-10 shrink-0" :title="t('Log a complaint')" :aria-label="t('Log a complaint')" @click="act(c, 'ticket')"><LifeBuoy class="size-4" /></Button>
                            <a v-if="!c.phone_masked" :href="tel(c.phone)" class="inline-flex size-10 shrink-0 items-center justify-center rounded-lg border text-success hover:bg-success-soft" :title="t('Call')" :aria-label="t('Call')"><Phone class="size-4" /></a>
                            <a v-if="!c.phone_masked" :href="wa(c.phone)" target="_blank" rel="noopener" class="inline-flex size-10 shrink-0 items-center justify-center rounded-lg border text-success hover:bg-success-soft" title="WhatsApp" aria-label="WhatsApp"><MessageCircle class="size-4" /></a>
                            <button v-else-if="can('customers.secret.reveal')" type="button" class="inline-flex size-10 shrink-0 items-center justify-center rounded-lg border text-success hover:bg-success-soft" :title="t('Call')" :aria-label="t('Call')" @click="reveal(c, 'tel')"><Phone class="size-4" /></button>
                            <Button v-if="canPay" class="h-10 flex-1 gap-1.5 whitespace-nowrap" @click="act(c, 'pay')"><Wallet class="size-4" />{{ t('Payment') }}</Button>
                            <DropdownMenu>
                                <DropdownMenuTrigger as-child>
                                    <Button variant="outline" size="icon" class="size-10 shrink-0" :aria-label="t('More actions')"><MoreHorizontal class="size-4" /></Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end" class="max-h-[var(--radix-dropdown-menu-content-available-height)] w-60 overflow-y-auto">
                                    <template v-for="(g, gi) in menu(c)" :key="g.title">
                                        <DropdownMenuSeparator v-if="gi > 0" />
                                        <DropdownMenuLabel class="text-xs font-medium text-muted-foreground">{{ g.title }}</DropdownMenuLabel>
                                        <DropdownMenuItem v-for="i in g.items" :key="i.label" class="py-2.5" :class="i.danger ? 'text-destructive focus:text-destructive' : ''" @select="i.run()">
                                            <component :is="i.icon" class="mr-2 size-4" />{{ i.label }}
                                        </DropdownMenuItem>
                                    </template>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </div>
                    </li>
                </ul>
            </div>

            <CustomerActionDialog :row="active?.row ?? null" :action="active?.action ?? null" :accounts="accounts" :packages="packages" :ticket="ticket" :teller-open="tellerOpen" @close="active = null" />

            <Transition enter-from-class="translate-y-2 opacity-0" leave-to-class="translate-y-2 opacity-0" enter-active-class="transition duration-200" leave-active-class="transition duration-200">
                <div
                    v-if="toast"
                    role="status"
                    class="fixed bottom-4 left-1/2 z-50 flex max-w-[92vw] -translate-x-1/2 items-center gap-2 rounded-xl px-4 py-3 text-sm font-medium shadow-lg"
                    :class="toast.error ? 'bg-destructive text-destructive-foreground' : 'bg-foreground text-background'"
                >
                    <component :is="toast.error ? Ban : CircleCheck" class="size-4 shrink-0" />{{ toast.text }}
                </div>
            </Transition>
            <div v-if="next"><Link :href="route('customers.index', { ...query(), after: next })" class="text-sm underline">{{ t('Next') }}</Link></div>
        </div>
    </AppLayout>
</template>
