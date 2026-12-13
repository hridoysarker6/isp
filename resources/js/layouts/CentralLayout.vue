<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import CentralSidebar from '@/components/CentralSidebar.vue';
import ThemeToggle from '@/components/ThemeToggle.vue';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';

const page = usePage<SharedData>();
</script>

<template>
    <AppShell variant="sidebar">
        <CentralSidebar />
        <AppContent variant="sidebar" class="overflow-x-hidden">
            <header class="sticky top-0 z-20 flex h-14 shrink-0 items-center gap-2 border-b bg-card/80 px-4 backdrop-blur supports-[backdrop-filter]:bg-card/70 md:rounded-t-xl md:px-5">
                <SidebarTrigger class="-ml-1" />
                <span class="ml-auto hidden text-sm text-muted-foreground sm:inline">Signed in as <span class="font-medium text-foreground">{{ page.props.auth.user?.name }}</span></span>
                <ThemeToggle class="ml-auto sm:ml-0" />
            </header>
            <main class="mx-auto w-full max-w-7xl space-y-6 p-4 md:p-6"><slot /></main>
        </AppContent>
    </AppShell>
</template>
