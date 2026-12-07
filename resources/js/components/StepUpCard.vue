<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { useI18n } from '@/lib/i18n';
import { useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

// Shows up when the last action needs the password again.
const { t } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const confirm = useForm({ current_password: '' });
const confirmPassword = () => confirm.post(route('step-up'), { preserveScroll: true, onSuccess: () => confirm.reset() });
</script>

<template>
    <Card v-if="errors.step_up">
        <CardHeader><CardTitle class="text-base">{{ t('Confirm your password') }}</CardTitle></CardHeader>
        <CardContent>
            <form class="flex max-w-md gap-2" @submit.prevent="confirmPassword">
                <Input v-model="confirm.current_password" type="password" :placeholder="t('Password')" autocomplete="current-password" />
                <Button :disabled="confirm.processing">{{ t('Confirm') }}</Button>
            </form>
            <InputError :message="confirm.errors.current_password" />
            <p class="mt-2 text-sm text-muted-foreground">{{ errors.step_up }} {{ t('Then repeat the action.') }}</p>
        </CardContent>
    </Card>
</template>
