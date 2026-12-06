<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { type SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/vue3';

const page = usePage<SharedData>();
</script>

<template>
    <div class="min-h-screen bg-background text-foreground">
        <header class="flex items-center justify-between border-b bg-card px-6 py-3">
            <div class="flex items-center gap-5 text-sm">
                <Link href="/tenants" class="font-semibold">{{ page.props.name }} · Platform admin</Link>
                <Link href="/tenants" class="text-muted-foreground hover:text-foreground">ISPs</Link>
                <Link href="/applications" class="text-muted-foreground hover:text-foreground">Applications</Link>
            </div>
            <div v-if="page.props.auth.user" class="flex items-center gap-3 text-sm">
                <span class="text-muted-foreground">{{ page.props.auth.user.name }}</span>
                <Button size="sm" variant="outline" @click="router.post('/logout')">Log out</Button>
            </div>
        </header>
        <main class="mx-auto max-w-6xl space-y-6 p-6"><slot /></main>
    </div>
</template>
