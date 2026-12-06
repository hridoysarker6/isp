<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import ResellerLayout from '@/layouts/ResellerLayout.vue';
import { useI18n } from '@/lib/i18n';
import { Head, router, useForm } from '@inertiajs/vue3';

defineProps<{ state: 'none' | 'pending' | 'revoked'; label: string | null }>();
const { t } = useI18n();
const form = useForm({ label: '' });
const send = () => form.post(route('collector.device.request'));
</script>

<template>
    <Head :title="t('Collector')" />
    <ResellerLayout :title="t('Collector')" :subtitle="t('This phone')">
        <div class="mx-auto max-w-md space-y-4">
            <template v-if="state === 'none'">
                <p class="text-sm text-muted-foreground">{{ t('This phone is not added yet. Give it a name and the ISP will approve it.') }}</p>
                <form class="space-y-2" @submit.prevent="send">
                    <Input v-model="form.label" :placeholder="t('e.g. Rafiq\'s Redmi')" required />
                    <Button class="w-full" :disabled="form.processing">{{ t('Ask to add this phone') }}</Button>
                    <InputError :message="form.errors.label || (form.errors as Record<string, string>).user" />
                </form>
            </template>
            <template v-else-if="state === 'pending'">
                <p class="rounded-md border p-4 text-sm">{{ t('Waiting for the ISP to approve') }} <strong>{{ label }}</strong>. {{ t('Open this page again after they do.') }}</p>
                <Button variant="outline" class="w-full" @click="router.reload()">{{ t('Check again') }}</Button>
            </template>
            <template v-else>
                <p class="rounded-md border border-destructive/50 bg-destructive/10 p-4 text-sm">{{ t('This phone was turned off by the ISP.') }}</p>
            </template>
        </div>
    </ResellerLayout>
</template>
