<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useI18n } from '@/lib/i18n';
import { usePage } from '@inertiajs/vue3';
import axios from 'axios';
import QRCode from 'qrcode';
import { computed, ref } from 'vue';

// The number is fetched only when someone presses the button, so each look is written to the data-access log.
// Seeing a number needs a fresh password check; the box for it opens right here.
const props = defineProps<{ url: string }>();
const { t } = useI18n();
// no right to see the number, no QR button (field masking applies here too)
const can = computed(() => ((usePage().props.permissions as string[] | undefined) ?? []).includes('customers.secret.reveal'));
const busy = ref(false);
const error = ref('');
const needPassword = ref(false);
const password = ref('');
const codes = ref<{ waImg: string; telImg: string } | null>(null);

const show = async () => {
    busy.value = true;
    error.value = '';
    try {
        const { data } = await axios.get<{ whatsapp: string; tel: string }>(props.url, { headers: { Accept: 'application/json' } });
        needPassword.value = false;
        codes.value = { waImg: await QRCode.toDataURL(data.whatsapp, { margin: 1, width: 180 }), telImg: await QRCode.toDataURL(data.tel, { margin: 1, width: 180 }) };
    } catch (e) {
        const res = axios.isAxiosError(e) ? e.response : undefined;
        if (res?.status === 403 && res.data?.step_up) needPassword.value = true;
        else error.value = res?.data?.message ?? t('You cannot see this number.');
    } finally {
        busy.value = false;
    }
};

const confirm = async () => {
    busy.value = true;
    error.value = '';
    try {
        await axios.post(route('step-up'), { current_password: password.value }, { headers: { Accept: 'application/json' } });
        password.value = '';
        await show();
    } catch {
        error.value = t('That password is not right.');
        busy.value = false;
    }
};
</script>

<template>
    <div v-if="can" class="space-y-2 text-sm">
        <Button v-if="!codes && !needPassword" size="sm" variant="outline" :disabled="busy" @click="show">{{ t('Show QR') }}</Button>
        <form v-if="needPassword" class="flex max-w-sm gap-2" @submit.prevent="confirm">
            <Input v-model="password" type="password" :placeholder="t('Password')" autocomplete="current-password" />
            <Button size="sm" :disabled="busy">{{ t('Confirm') }}</Button>
        </form>
        <p v-if="error" class="text-destructive">{{ error }}</p>
        <div v-if="codes" class="flex flex-wrap gap-4">
            <figure class="text-center"><img :src="codes.waImg" width="180" height="180" alt="WhatsApp" /><figcaption class="text-xs text-muted-foreground">{{ t('Scan to WhatsApp') }}</figcaption></figure>
            <figure class="text-center"><img :src="codes.telImg" width="180" height="180" alt="Call" /><figcaption class="text-xs text-muted-foreground">{{ t('Scan to call') }}</figcaption></figure>
            <Button size="sm" variant="ghost" @click="codes = null">{{ t('Hide') }}</Button>
        </div>
    </div>
</template>
