<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import type { BreadcrumbItem, SharedData } from '@/types';
import { Head, usePage } from '@inertiajs/vue3';
import { Activity, ClipboardCheck, ShieldCheck, Users } from 'lucide-vue-next';
import { computed } from 'vue';

defineProps<{
    stats: { staff: number; roles: number; events24h: number; pendingApprovals: number };
    recent: { action: string; result: string; at: string | null }[];
}>();

const { t, n, dateTime } = useI18n();
const breadcrumbs = computed<BreadcrumbItem[]>(() => [{ title: t('Dashboard'), href: '/dashboard' }]);
const page = usePage<SharedData>();
const firstName = computed(() => page.props.auth.user.name.split(' ')[0]);

const cards = [
    { key: 'staff', label: 'Active staff', icon: Users },
    { key: 'roles', label: 'Roles', icon: ShieldCheck },
    { key: 'events24h', label: 'Audit events (24h)', icon: Activity },
    { key: 'pendingApprovals', label: 'Pending approvals', icon: ClipboardCheck },
] as const;
</script>

<template>
    <Head :title="t('Dashboard')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex flex-1 flex-col gap-6 p-4">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">{{ t('Welcome, :name', { name: firstName }) }}</h1>
                <p class="text-sm text-muted-foreground">{{ page.props.tenant?.name }}</p>
            </div>

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <Card v-for="c in cards" :key="c.key">
                    <CardHeader class="flex flex-row items-center justify-between space-y-0 pb-2">
                        <CardDescription>{{ t(c.label) }}</CardDescription>
                        <component :is="c.icon" class="size-4 text-muted-foreground" />
                    </CardHeader>
                    <CardContent>
                        <div class="text-3xl font-bold">{{ n(stats[c.key]) }}</div>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader>
                    <CardTitle>{{ t('Recent activity') }}</CardTitle>
                    <CardDescription>{{ t('Latest entries in the audit log') }}</CardDescription>
                </CardHeader>
                <CardContent>
                    <p v-if="recent.length === 0" class="text-sm text-muted-foreground">{{ t('Nothing recorded yet.') }}</p>
                    <ul v-else class="divide-y">
                        <li v-for="(r, i) in recent" :key="i" class="flex items-center justify-between py-2 text-sm">
                            <span class="font-mono">{{ r.action }}</span>
                            <span class="flex items-center gap-3">
                                <Badge :variant="r.result === 'allowed' ? 'secondary' : 'destructive'">{{ t(String(r.result)) }}</Badge>
                                <span class="text-muted-foreground">{{ dateTime(r.at) }}</span>
                            </span>
                        </li>
                    </ul>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
