<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Device { id: number; label: string; status: string; user_agent: string | null; last_seen_at: string | null; created_at: string; user_name: string; email: string }
defineProps<{ devices: Device[] }>();

const { t } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Phones'), href: '/admin/devices' }];
const act = (name: string, id: number) => router.post(route(name, { device: id }), {}, { preserveScroll: true });
</script>

<template>
    <Head :title="t('Phones')" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto w-full max-w-4xl space-y-4 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Phones') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <p class="text-sm text-muted-foreground">{{ t('A field user\'s phone must be approved here before the collector app opens on it. Turn a phone off if it is lost or the person leaves.') }}</p>
                    <p v-if="!devices.length" class="text-sm text-muted-foreground">{{ t('No phones yet.') }}</p>
                    <ul v-else class="divide-y text-sm">
                        <li v-for="d in devices" :key="d.id" class="flex flex-wrap items-center justify-between gap-2 py-3">
                            <span>
                                <span class="font-medium">{{ d.label }}</span> <Badge :variant="d.status === 'approved' ? 'secondary' : d.status === 'revoked' ? 'destructive' : 'default'">{{ t(d.status) }}</Badge><br />
                                <span class="text-xs text-muted-foreground">{{ d.user_name }} · {{ d.email }} · {{ t('Last seen') }}: {{ d.last_seen_at ?? '—' }}</span><br />
                                <span class="text-xs text-muted-foreground">{{ d.user_agent }}</span>
                            </span>
                            <span class="flex gap-1">
                                <Button v-if="d.status === 'pending'" size="sm" @click="act('admin.devices.approve', d.id)">{{ t('Approve') }}</Button>
                                <Button v-if="d.status !== 'revoked'" size="sm" variant="outline" @click="act('admin.devices.revoke', d.id)">{{ d.status === 'pending' ? t('Refuse') : t('Turn off') }}</Button>
                            </span>
                        </li>
                    </ul>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
