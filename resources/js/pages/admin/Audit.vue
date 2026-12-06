<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { useI18n } from '@/lib/i18n';
import { Head } from '@inertiajs/vue3';

interface Log {
    id: number;
    action: string;
    result: string;
    reason: string | null;
    via: string;
    ip: string | null;
    created_at: string;
    user: string | null;
}
defineProps<{ logs: Log[] }>();
const { t, dateTime } = useI18n();
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Audit log'), href: '/admin/audit' }];
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Audit log')" />
        <div class="p-4">
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Latest 100 events') }}</CardTitle></CardHeader>
                <CardContent>
                    <table class="w-full text-sm">
                        <thead class="text-left text-muted-foreground">
                            <tr><th class="py-1">{{ t('When') }}</th><th>{{ t('Who') }}</th><th>{{ t('Action') }}</th><th>{{ t('Result') }}</th><th>{{ t('Via') }}</th><th>{{ t('Reason') }}</th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="l in logs" :key="l.id" class="border-t">
                                <td class="py-1">{{ dateTime(l.created_at) }}</td>
                                <td>{{ l.user ?? '—' }}</td>
                                <td>{{ l.action }}</td>
                                <td><Badge :variant="l.result === 'allowed' ? 'default' : 'destructive'">{{ t(String(l.result)) }}</Badge></td>
                                <td>{{ l.via }}</td>
                                <td class="text-muted-foreground">{{ l.reason }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
