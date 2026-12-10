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
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';

interface Gateway {
    provider: string;
    label: string;
    mode: string;
    is_enabled: boolean;
    money_account_id: number | null;
    filled: Record<string, boolean>;
    plain: Record<string, string>;
    last_checked_at: string | null;
    last_check_ok: boolean | null;
    last_check_message: string | null;
    webhook_url: string | null;
}
interface Field { key: string; label: string; secret: boolean; multiline?: boolean }
const props = defineProps<{
    gateways: Gateway[];
    fields: Record<string, Field[]>;
    accounts: { id: number; code: string; name: string; kind: string }[];
    testResult: { provider: string; ok: boolean; message: string } | null;
    attempts: { uuid: string; provider: string; mode: string; amount_minor: number; paid_minor: number | null; status: string; flag: string | null; failure_reason: string | null; created_at: string; customer: string }[];
}>();

const { t, n } = useI18n();
const taka = (m: number) => `৳${n(Math.trunc(m / 100))}`;
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Online payments'), href: '/admin/gateways' }];
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';

// One small form per provider. Secrets are never sent to the page, so a blank secret means "keep what is saved".
const forms = reactive(
    Object.fromEntries(
        props.gateways.map((g) => [
            g.provider,
            useForm({ mode: g.mode, money_account_id: g.money_account_id as number | null, values: Object.fromEntries(props.fields[g.provider].map((f) => [f.key, g.plain[f.key] ?? ''])) as Record<string, string> }),
        ]),
    ),
);

const save = (g: Gateway) => forms[g.provider].put(route('admin.gateways.save', { provider: g.provider }), { preserveScroll: true, onSuccess: () => props.fields[g.provider].filter((f) => f.secret).forEach((f) => (forms[g.provider].values[f.key] = '')) });
const test = (g: Gateway) => router.post(route('admin.gateways.test', { provider: g.provider }), {}, { preserveScroll: true });
const toggle = (g: Gateway) => router.patch(route('admin.gateways.toggle', { provider: g.provider }), { enabled: !g.is_enabled }, { preserveScroll: true });
const rotate = (g: Gateway) => {
    if (window.confirm(t('Make a new callback address? The provider must be given the new one, and the old one stops working.'))) router.post(route('admin.gateways.rotate', { provider: g.provider }), {}, { preserveScroll: true });
};
const copy = (text: string) => navigator.clipboard?.writeText(text);
const result = (g: Gateway) => (props.testResult?.provider === g.provider ? props.testResult : null);
const modeLabel = (m: string) => (m === 'live' ? t('Live') : t('Sandbox'));
</script>

<template>
    <Head :title="t('Online payments')" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="space-y-4 p-4">
            <p class="max-w-3xl text-sm text-muted-foreground">
                {{ t('Customers pay through your own merchant account with each provider. The money goes straight to you. Keys are stored encrypted and are never shown again.') }}
            </p>
            <StepUpCard />
            <InputError :message="errors.user" />

            <Card v-for="g in gateways" :key="g.provider">
                <CardHeader>
                    <CardTitle class="flex items-center gap-2 text-base">
                        {{ g.label }}
                        <Badge :variant="g.is_enabled ? 'default' : 'secondary'">{{ g.is_enabled ? t('On') : t('Off') }}</Badge>
                        <Badge variant="secondary">{{ modeLabel(g.mode) }}</Badge>
                    </CardTitle>
                </CardHeader>
                <CardContent class="space-y-4">
                    <form class="grid max-w-3xl gap-3 md:grid-cols-2" @submit.prevent="save(g)">
                        <div v-for="f in fields[g.provider]" :key="f.key" class="grid gap-1" :class="f.multiline ? 'md:col-span-2' : ''">
                            <Label :for="`${g.provider}-${f.key}`">{{ t(f.label) }}</Label>
                            <textarea v-if="f.multiline" :id="`${g.provider}-${f.key}`" v-model="forms[g.provider].values[f.key]" rows="3" class="rounded-md border bg-background px-2 py-1 font-mono text-xs" :placeholder="g.filled[f.key] && f.secret ? t('Saved. Leave blank to keep it.') : ''" />
                            <Input v-else :id="`${g.provider}-${f.key}`" v-model="forms[g.provider].values[f.key]" :type="f.secret ? 'password' : 'text'" autocomplete="off" :placeholder="g.filled[f.key] && f.secret ? t('Saved. Leave blank to keep it.') : ''" />
                        </div>
                        <div class="grid gap-1">
                            <Label :for="`${g.provider}-mode`">{{ t('Mode') }}</Label>
                            <select :id="`${g.provider}-mode`" v-model="forms[g.provider].mode" :class="sel"><option value="sandbox">{{ t('Sandbox') }}</option><option value="live">{{ t('Live') }}</option></select>
                        </div>
                        <div class="grid gap-1">
                            <Label :for="`${g.provider}-acct`">{{ t('Pays into') }}</Label>
                            <select :id="`${g.provider}-acct`" v-model="forms[g.provider].money_account_id" :class="sel"><option :value="null">{{ t('Choose an account') }}</option><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select>
                        </div>
                        <div class="flex flex-wrap items-center gap-2 md:col-span-2">
                            <Button :disabled="forms[g.provider].processing">{{ t('Save') }}</Button>
                            <Button type="button" variant="outline" :disabled="!Object.values(g.filled).every(Boolean)" @click="test(g)">{{ t('Test connection') }}</Button>
                            <Button type="button" variant="outline" :disabled="!g.is_enabled && !g.last_check_ok" @click="toggle(g)">{{ g.is_enabled ? t('Switch off') : t('Switch on') }}</Button>
                        </div>
                    </form>

                    <p v-if="result(g)" class="text-sm" :class="result(g)!.ok ? 'text-green-600' : 'text-destructive'">{{ t(result(g)!.message) }}</p>
                    <p v-else-if="g.last_checked_at" class="text-sm" :class="g.last_check_ok ? 'text-muted-foreground' : 'text-destructive'">{{ t('Last test') }}: {{ g.last_checked_at }} · {{ g.last_check_message ? t(g.last_check_message) : '' }}</p>
                    <p v-else class="text-sm text-muted-foreground">{{ t('Not tested yet.') }}</p>

                    <div v-if="g.webhook_url" class="space-y-1 border-t pt-3">
                        <p class="text-sm font-medium">{{ t('Callback address') }}</p>
                        <p class="text-xs text-muted-foreground">{{ t('Give this address to the provider, so it can tell us when a customer has paid. Keep it secret.') }}</p>
                        <div class="flex flex-wrap items-center gap-2">
                            <code class="rounded bg-muted px-2 py-1 text-xs break-all">{{ g.webhook_url }}</code>
                            <Button size="sm" variant="outline" type="button" @click="copy(g.webhook_url!)">{{ t('Copy') }}</Button>
                            <Button size="sm" variant="outline" type="button" @click="rotate(g)">{{ t('Make a new one') }}</Button>
                        </div>
                    </div>
                </CardContent>
            </Card>
            <Card v-if="attempts.length">
                <CardHeader><CardTitle class="text-base">{{ t('Recent online payments') }}</CardTitle></CardHeader>
                <CardContent>
                    <table class="w-full text-sm">
                        <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('When') }}</th><th>{{ t('Customer') }}</th><th>{{ t('Provider') }}</th><th>{{ t('Amount') }}</th><th>{{ t('Status') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="a in attempts" :key="a.uuid" class="border-t">
                                <td class="py-1">{{ a.created_at }}</td><td>{{ a.customer }}</td>
                                <td>{{ a.provider }} <Badge v-if="a.mode === 'sandbox'" variant="secondary">{{ t('Sandbox') }}</Badge></td>
                                <td>{{ taka(a.paid_minor ?? a.amount_minor) }}</td>
                                <td><Badge :variant="a.status === 'succeeded' ? 'default' : 'secondary'">{{ t(a.status) }}</Badge> <span v-if="a.flag" class="text-xs text-destructive">{{ t(a.flag) }}</span></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
