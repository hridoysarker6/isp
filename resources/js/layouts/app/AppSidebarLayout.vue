<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import { Button } from '@/components/ui/button';
import { useBranding } from '@/composables/useBranding';
import { useI18n } from '@/lib/i18n';
import type { BreadcrumbItemType, SharedData } from '@/types';
import { router, usePage } from '@inertiajs/vue3';

interface Props {
    breadcrumbs?: BreadcrumbItemType[];
}

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});

const page = usePage<SharedData>();
const { t } = useI18n();
useBranding();
</script>

<template>
    <AppShell variant="sidebar">
        <AppSidebar />
        <AppContent variant="sidebar">
            <div v-if="page.props.impersonating" class="flex items-center justify-between gap-3 bg-amber-100 px-4 py-2 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100">
                <span>{{ t('Platform support view: read-only. Nothing can be changed here.') }}</span>
                <Button size="sm" variant="outline" @click="router.post('/impersonation/stop')">{{ t('Leave') }}</Button>
            </div>
            <div v-if="page.props.errors?.readonly" role="alert" class="bg-destructive/10 px-4 py-2 text-sm text-destructive">
                {{ page.props.errors.readonly }}
            </div>
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <slot />
        </AppContent>
    </AppShell>
</template>
