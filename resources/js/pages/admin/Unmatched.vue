<script setup lang="ts">
import InputError from '@/components/InputError.vue';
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

interface Row {
    id: number; provider: string; trx_id: string; amount_minor: number; sender_msisdn: string | null; received_at: string; status: string; chain_status: string;
    match_confidence: number | null; match_reason: string | null; suggested: string | null; suggested_code: string | null;
}
interface Account { id: number; code: string; name: string; kind: string }
interface Report { verified: number; added: number; amount_mismatch: string[]; not_on_statement: string[] }
defineProps<{ queue: Row[]; accounts: Account[]; deviceToken: string | null; report: Report | null }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Unmatched payments'), href: '/admin/unmatched' }];
const taka = (minor: number) => `৳${n((minor / 100).toFixed(2).replace(/\.00$/, ''))}`;
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';

const codes = reactive<Record<number, string>>({});
const remember = reactive<Record<number, boolean>>({});
const match = (r: Row) => router.post(route('admin.unmatched.match', { incoming: r.id }), { customer_code: codes[r.id] ?? r.suggested_code ?? '', remember: remember[r.id] ?? false }, { preserveScroll: true });
const reject = (r: Row) => { const reason = window.prompt(t('Why is this rejected?')); if (reason) router.post(route('admin.unmatched.reject', { incoming: r.id }), { reason }, { preserveScroll: true }); };

const dev = useForm({ name: '', money_account_id: '' as number | '' });
const registerDevice = () => dev.post(route('admin.sms-forwarders.store'), { preserveScroll: true, onSuccess: () => dev.reset('name') });
const stmt = useForm({ money_account_id: '' as number | '', provider: 'bkash', csv: '' });
const importStatement = () => stmt.post(route('admin.statements.import'), { preserveScroll: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Unmatched payments')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Money that arrived and needs a customer') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <p v-if="!queue.length" class="p-4 text-sm text-muted-foreground">{{ t('Nothing waiting.') }}</p>
                    <table v-else class="w-full text-sm">
                        <tbody>
                            <tr v-for="r in queue" :key="r.id" class="border-b align-top last:border-0">
                                <td class="p-3"><div class="font-medium">{{ taka(r.amount_minor) }} <span class="text-xs text-muted-foreground">{{ r.provider }}</span></div><div class="font-mono text-xs">{{ r.trx_id }}</div><div class="text-xs text-muted-foreground">{{ r.received_at }}</div></td>
                                <td class="p-3 text-xs">{{ r.sender_msisdn }}<div v-if="r.suggested" class="text-muted-foreground">{{ t('Looks like') }} {{ r.suggested }} ({{ r.match_confidence }}%)</div><div class="text-muted-foreground">{{ r.match_reason }}</div></td>
                                <td class="p-3"><Badge v-if="r.chain_status === 'broken'" variant="destructive">{{ t('balance chain broken') }}</Badge><Badge v-else-if="r.status === 'conflict'" variant="destructive">{{ t('conflict') }}</Badge></td>
                                <td class="space-y-1 p-3">
                                    <div class="flex gap-2"><Input :model-value="codes[r.id] ?? r.suggested_code ?? ''" class="h-8 w-32" :placeholder="t('Customer code')" @update:model-value="codes[r.id] = String($event)" /><Button size="sm" @click="match(r)">{{ t('Match') }}</Button><Button size="sm" variant="ghost" @click="reject(r)">{{ t('Reject') }}</Button></div>
                                    <label class="flex items-center gap-2 text-xs"><input v-model="remember[r.id]" type="checkbox" /> {{ t('Remember this number for the customer') }}</label>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('SMS forwarder phone') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <p class="text-sm text-muted-foreground">{{ t('The phone that holds the bKash or Nagad SIM posts every confirmation SMS to /api/v1/sms-forward with the header X-Device-Token.') }}</p>
                    <form class="flex flex-wrap items-end gap-2" @submit.prevent="registerDevice">
                        <div class="grid gap-1"><Label>{{ t('Name') }}</Label><Input v-model="dev.name" class="w-48" /></div>
                        <div class="grid gap-1"><Label>{{ t('Number it receives on') }}</Label><select v-model="dev.money_account_id" :class="sel"><option value="">—</option><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></div>
                        <Button size="sm">{{ t('Register phone') }}</Button>
                    </form>
                    <p v-if="deviceToken" class="rounded-md border p-3 font-mono text-xs break-all">{{ deviceToken }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Compare with a provider statement') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <p class="text-sm text-muted-foreground">{{ t('Paste CSV lines: transaction id, amount, date (YYYY-MM-DD).') }}</p>
                    <form class="space-y-2" @submit.prevent="importStatement">
                        <div class="flex gap-2">
                            <select v-model="stmt.money_account_id" :class="sel"><option value="">—</option><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select>
                            <select v-model="stmt.provider" :class="sel"><option v-for="p in ['bkash', 'nagad', 'rocket', 'bank']" :key="p" :value="p">{{ t(p) }}</option></select>
                        </div>
                        <textarea v-model="stmt.csv" rows="5" class="w-full rounded-md border bg-background p-2 font-mono text-xs" />
                        <Button size="sm">{{ t('Compare') }}</Button>
                    </form>
                    <div v-if="report" class="rounded-md border p-3 text-sm">
                        <div>{{ t('Verified') }}: {{ report.verified }} · {{ t('Not known before') }}: {{ report.added }}</div>
                        <div v-if="report.amount_mismatch.length">{{ t('Amount differs') }}: {{ report.amount_mismatch.join(', ') }}</div>
                        <div v-if="report.not_on_statement.length" class="text-destructive">{{ t('In our records but not on the statement') }}: {{ report.not_on_statement.join(', ') }}</div>
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
