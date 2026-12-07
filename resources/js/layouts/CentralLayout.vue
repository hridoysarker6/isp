<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import CentralSidebar from '@/components/CentralSidebar.vue';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';

const page = usePage<SharedData>();
</script>

<template>
    <AppShell variant="sidebar">
        <CentralSidebar />
        <AppContent variant="sidebar" class="overflow-x-hidden">
            <header class="flex h-14 shrink-0 items-center gap-2 border-b border-sidebar-border/70 px-4">
                <SidebarTrigger class="-ml-1" />
                <span class="text-sm text-muted-foreground">Signed in as {{ page.props.auth.user?.name }}</span>
            </header>
            <main class="mx-auto w-full max-w-6xl space-y-6 p-6"><slot /></main>
        </AppContent>
    </AppShell>
</template>
