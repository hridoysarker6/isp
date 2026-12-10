<script setup lang="ts">
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';

interface Slip { month: string; paid_on: string; name: string; designation: string | null; base_minor: number; allowance_minor: number; bonus_minor: number; deduction_minor: number; advance_recovery_minor: number; net_minor: number }
defineProps<{ slip: Slip }>();
const { t, n } = useI18n();
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Payroll'), href: '/admin/payroll' }];
const money = (m: number) => '৳' + n(m / 100);
const print = () => window.print();
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Pay slip')" />
        <div class="mx-auto max-w-md space-y-4 p-4 text-sm">
            <h1 class="text-lg font-semibold">{{ t('Pay slip') }} — {{ slip.month }}</h1>
            <div><b>{{ slip.name }}</b><span v-if="slip.designation" class="text-muted-foreground"> · {{ slip.designation }}</span></div>
            <table class="w-full">
                <tbody>
                    <tr><td class="py-1">{{ t('Base') }}</td><td class="text-right">{{ money(slip.base_minor) }}</td></tr>
                    <tr><td class="py-1">{{ t('Allowance') }}</td><td class="text-right">{{ money(slip.allowance_minor) }}</td></tr>
                    <tr><td class="py-1">{{ t('Bonus') }}</td><td class="text-right">{{ money(slip.bonus_minor) }}</td></tr>
                    <tr><td class="py-1">{{ t('Deduction') }}</td><td class="text-right">−{{ money(slip.deduction_minor) }}</td></tr>
                    <tr><td class="py-1">{{ t('Advance back') }}</td><td class="text-right">−{{ money(slip.advance_recovery_minor) }}</td></tr>
                    <tr class="border-t font-semibold"><td class="py-1">{{ t('Net') }}</td><td class="text-right">{{ money(slip.net_minor) }}</td></tr>
                </tbody>
            </table>
            <p class="text-muted-foreground">{{ t('Paid on') }} {{ slip.paid_on }}</p>
            <Button class="print:hidden" variant="outline" @click="print">{{ t('Print') }}</Button>
        </div>
    </AppLayout>
</template>
