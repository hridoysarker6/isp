<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { useI18n } from '@/lib/i18n';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Pay {
    name: string; code: string; level: string; reason: 'overdue' | 'expired' | 'other' | null; owed_minor: number; overdue_minor: number; expires_on: string | null;
    accounts: { name: string; kind: string; number: string | null }[]; claim_url: string;
    online: { provider: string; label: string }[]; online_url: string;
}
const props = defineProps<{ pay: Pay }>();

const { t, n } = useI18n();
const flash = computed(() => (usePage().props.flash as string | null) ?? null);
const taka = (m: number) => `৳${n(Math.trunc(m / 100))}`;
const form = useForm({ trx_id: '', method: 'bkash' });
const payOnline = (provider: string) => router.post(props.pay.online_url, { provider }, { preserveScroll: true });
const send = () => form.post(props.pay.claim_url, { preserveScroll: true, onSuccess: () => form.reset('trx_id') });
</script>

<template>
    <Head :title="t('Pay your bill')" />
    <AuthLayout :title="t('Pay your bill')" :description="`${pay.name} · ${pay.code}`">
        <div class="space-y-4 text-sm">
            <p v-if="flash" class="rounded-md border p-3">{{ flash }}</p>
            <div class="rounded-md border p-4">
                <p v-if="pay.reason === 'overdue'">{{ t('Your connection is limited because a bill is overdue.') }}</p>
                <p v-else-if="pay.reason === 'expired'">{{ t('Your connection is limited because it has expired.') }}</p>
                <p v-else-if="pay.reason === 'other'">{{ t('Your connection is off for another reason. Please contact us.') }}</p>
                <p v-else>{{ t('Your connection is running normally.') }}</p>
                <p v-if="pay.owed_minor > 0" class="mt-2 text-2xl font-semibold">{{ taka(pay.owed_minor) }}</p>
                <p v-if="pay.expires_on" class="text-muted-foreground">{{ t('Valid until') }} {{ pay.expires_on }}</p>
            </div>
            <div v-if="pay.online.length && pay.owed_minor > 0" class="space-y-2">
                <p class="font-medium">{{ t('Pay online now') }}</p>
                <Button v-for="o in pay.online" :key="o.provider" class="w-full" type="button" @click="payOnline(o.provider)">{{ t('Pay') }} {{ taka(pay.owed_minor) }} — {{ o.label }}</Button>
                <InputError :message="(form.errors as Record<string, string>).user" />
            </div>
            <div v-if="pay.accounts.length" class="space-y-1">
                <p class="font-medium">{{ t('Send the money to') }}</p>
                <p v-for="a in pay.accounts" :key="a.name + a.number">{{ t(String(a.kind)) }} — {{ a.number ?? a.name }}</p>
                <p class="text-muted-foreground">{{ t('Your line switches on within a minute or two after we see the payment. If not, restart your router.') }}</p>
            </div>
            <form class="space-y-2" @submit.prevent="send">
                <p class="font-medium">{{ t('I have already paid') }}</p>
                <select v-model="form.method" class="w-full rounded-md border bg-background px-2 py-2"><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="rocket">Rocket</option><option value="bank">{{ t('Bank') }}</option></select>
                <Input v-model="form.trx_id" :placeholder="t('Transaction ID')" />
                <InputError :message="form.errors.trx_id || (form.errors as Record<string, string>).user" />
                <Button class="w-full" :disabled="form.processing">{{ t('Tell us') }}</Button>
            </form>
        </div>
    </AuthLayout>
</template>
