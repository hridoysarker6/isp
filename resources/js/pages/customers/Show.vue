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
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Connection { id: number; type: string; pppoe_username: string | null; status: string; service_level: string; billing_type: string; package: string; price_minor: number }
interface Doc { id: number; kind: string; name: string; mime: string; size_bytes: number; approved: boolean; created_at: string }
interface Customer {
    id: number; code: string; name: string; father_name: string | null; phone: string; phone_alt: string | null; email: string | null;
    address: string | null; area: string | null; customer_type: string; status: string; joined_at: string | null; billing_mode: string;
    notes: string | null; tags: string[]; connections: Connection[]; history: { from_status: string | null; to_status: string; reason: string | null; created_at: string }[];
    payment_numbers: { id: number; method: string; number: string; label: string | null }[]; documents: Doc[] | null;
}
const props = defineProps<{ customer: Customer }>();

const { t, n, dateTime } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Customers'), href: '/customers' }, { title: props.customer.code, href: `/customers/${props.customer.id}` }];
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';
const id = props.customer.id;
const setStatus = (status: string) => router.patch(route('customers.status', { customer: id }), { status }, { preserveScroll: true });

const newTag = ref('');
const saveTags = (tags: string[]) => router.put(route('customers.tags', { customer: id }), { tags }, { preserveScroll: true });
const addTag = () => {
    if (newTag.value.trim()) saveTags([...props.customer.tags, newTag.value.trim()]);
    newTag.value = '';
};

const pay = useForm({ method: 'bkash', number: '', label: '' });
const addPay = () => pay.post(route('customers.payment-numbers.store', { customer: id }), { preserveScroll: true, onSuccess: () => pay.reset('number', 'label') });
const removePay = (nid: number) => router.delete(route('customers.payment-numbers.destroy', { customer: id, number: nid }), { preserveScroll: true });

const doc = useForm<{ kind: string; file: File | null }>({ kind: 'nid_front', file: null });
const upload = () => doc.post(route('customers.documents.store', { customer: id }), { preserveScroll: true, forceFormData: true, onSuccess: () => doc.reset('file') });
const approve = (d: Doc) => router.post(route('customers.documents.approve', { customer: id, document: d.id }), {}, { preserveScroll: true });
const kb = (b: number) => `${n(Math.max(1, Math.round(b / 1024)))} KB`;
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="customer.name" />
        <div class="space-y-6 p-4">
            <InputError :message="errors.user" />
            <Card>
                <CardHeader>
                    <CardTitle class="flex flex-wrap items-center gap-2 text-lg">
                        {{ customer.name }} <span class="font-mono text-sm font-normal text-muted-foreground">{{ customer.code }}</span>
                        <Badge>{{ t(String(customer.status)) }}</Badge>
                    </CardTitle>
                </CardHeader>
                <CardContent class="grid gap-2 text-sm md:grid-cols-2">
                    <div>{{ t('Phone') }}: {{ customer.phone }} <span v-if="customer.phone_alt">/ {{ customer.phone_alt }}</span></div>
                    <div>{{ t('Address') }}: {{ customer.address || '—' }} {{ customer.area }}</div>
                    <div class="md:col-span-2"><ContactQr :url="route('customers.contact', { customer: id })" /></div>
                    <div>{{ t('Joined') }}: {{ customer.joined_at ? dateTime(customer.joined_at) : '—' }}</div>
                    <div>{{ t('Type') }}: {{ customer.customer_type }}</div>
                    <div class="flex flex-wrap items-center gap-1 md:col-span-2">
                        <Badge v-for="(tg, i) in customer.tags" :key="tg" variant="secondary" class="gap-1">{{ tg }}
                            <button type="button" class="opacity-60 hover:opacity-100" @click="saveTags(customer.tags.filter((_, j) => j !== i))">×</button>
                        </Badge>
                        <form class="flex gap-1" @submit.prevent="addTag"><Input v-model="newTag" class="h-7 w-32" :placeholder="t('Add tag')" /></form>
                    </div>
                    <div class="flex flex-wrap gap-2 md:col-span-2">
                        <Button v-for="s in ['active', 'blocked', 'left'].filter((x) => x !== customer.status)" :key="s" size="sm" variant="outline" @click="setStatus(s)">{{ t('Mark as') }} {{ s }}</Button>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Connections') }}</CardTitle></CardHeader>
                <CardContent class="space-y-2">
                    <p v-if="!customer.connections.length" class="text-sm text-muted-foreground">{{ t('No connection yet.') }}</p>
                    <Link v-for="c in customer.connections" :key="c.id" :href="route('customers.connections.show', { customer: customer.id, connection: c.id })" class="flex flex-wrap items-center gap-2 rounded-md border p-3 text-sm hover:bg-muted">
                        <span class="font-medium">{{ c.package }}</span>
                        <Badge variant="secondary">{{ t(String(c.type)) }}</Badge>
                        <Badge variant="secondary">{{ c.billing_type }}</Badge>
                        <Badge>{{ t(String(c.status)) }}</Badge>
                        <span v-if="c.pppoe_username" class="font-mono text-muted-foreground">{{ c.pppoe_username }}</span>
                        <span class="ml-auto">৳{{ n(c.price_minor / 100) }}</span>
                    </Link>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Payment numbers') }}</CardTitle></CardHeader>
                <CardContent class="space-y-2">
                    <div v-for="p in customer.payment_numbers" :key="p.id" class="flex items-center gap-2 text-sm">
                        <Badge variant="secondary">{{ t(String(p.method)) }}</Badge><span class="font-mono">{{ p.number }}</span><span class="text-muted-foreground">{{ p.label }}</span>
                        <Button size="sm" variant="ghost" class="ml-auto" @click="removePay(p.id)">{{ t('Remove') }}</Button>
                    </div>
                    <form class="flex flex-wrap items-end gap-2" @submit.prevent="addPay">
                        <select v-model="pay.method" :class="sel"><option v-for="m in ['bkash', 'nagad', 'rocket', 'bank']" :key="m" :value="m">{{ t(m) }}</option></select>
                        <Input v-model="pay.number" class="w-48" :placeholder="t('Number')" /><Input v-model="pay.label" class="w-40" :placeholder="t('Label (optional)')" />
                        <Button size="sm" :disabled="pay.processing">{{ t('Add') }}</Button>
                    </form>
                </CardContent>
            </Card>

            <Card v-if="customer.documents !== null">
                <CardHeader><CardTitle class="text-base">{{ t('KYC documents') }}</CardTitle></CardHeader>
                <CardContent class="space-y-2">
                    <div v-for="d in customer.documents" :key="d.id" class="flex flex-wrap items-center gap-2 text-sm">
                        <Badge variant="secondary">{{ t(String(d.kind)) }}</Badge>
                        <a :href="route('customers.documents.show', { customer: customer.id, document: d.id })" target="_blank" rel="noopener" class="underline">{{ d.name }}</a>
                        <span class="text-muted-foreground">{{ kb(d.size_bytes) }}</span>
                        <Badge v-if="d.approved">{{ t('approved') }}</Badge>
                        <Button v-else size="sm" variant="outline" class="ml-auto" @click="approve(d)">{{ t('Approve') }}</Button>
                    </div>
                    <form class="flex flex-wrap items-end gap-2" @submit.prevent="upload">
                        <select v-model="doc.kind" :class="sel"><option v-for="k in ['nid_front', 'nid_back', 'photo', 'other']" :key="k" :value="k">{{ t(k) }}</option></select>
                        <input type="file" accept=".jpg,.jpeg,.png,.pdf" class="text-sm" @change="doc.file = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                        <Button size="sm" :disabled="doc.processing || !doc.file">{{ t('Upload') }}</Button>
                    </form>
                    <InputError :message="doc.errors.file || doc.errors.kind" />
                    <p class="text-xs text-muted-foreground">{{ t('JPG, PNG or PDF up to 5 MB. Every time a file is opened it is written to the audit log.') }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Status history') }}</CardTitle></CardHeader>
                <CardContent class="space-y-1 text-sm">
                    <div v-for="(h, i) in customer.history" :key="i" class="text-muted-foreground">
                        {{ dateTime(h.created_at) }} — {{ h.from_status ?? '∅' }} → {{ h.to_status }} <span v-if="h.reason">({{ h.reason }})</span>
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
