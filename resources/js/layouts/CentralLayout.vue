<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { type SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const page = usePage<SharedData>();
const links = [
    { href: '/dashboard', label: 'Dashboard' },
    { href: '/tenants', label: 'ISPs' },
    { href: '/applications', label: 'Applications' },
    { href: '/plans', label: 'Plans' },
    { href: '/audit', label: 'Audit log' },
];
const path = computed(() => page.url.split('?')[0]);
const active = (href: string) => path.value === href || path.value.startsWith(href + '/');
</script>

<template>
    <div class="min-h-screen bg-background text-foreground">
        <header class="flex items-center justify-between border-b bg-card px-6 py-3">
            <div class="flex items-center gap-5 text-sm">
                <Link href="/dashboard" class="font-semibold">{{ page.props.name }} · Platform admin</Link>
                <Link v-for="l in links" :key="l.href" :href="l.href" :class="active(l.href) ? 'font-medium text-foreground' : 'text-muted-foreground hover:text-foreground'">{{ l.label }}</Link>
            </div>
            <div v-if="page.props.auth.user" class="flex items-center gap-3 text-sm">
                <span class="text-muted-foreground">{{ page.props.auth.user.name }}</span>
                <Button size="sm" variant="outline" @click="router.post('/logout')">Log out</Button>
            </div>
        </header>
        <main class="mx-auto max-w-6xl space-y-6 p-6"><slot /></main>
    </div>
</template>
