<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/vue3';

defineProps<{ title: string; subtitle?: string }>();
const page = usePage<SharedData>();
</script>

<template>
    <div class="min-h-screen bg-background text-foreground">
        <header class="flex items-center justify-between border-b bg-card px-5 py-3">
            <div>
                <p class="font-semibold">{{ title }}</p>
                <p v-if="subtitle" class="text-xs text-muted-foreground">{{ subtitle }}</p>
            </div>
            <div class="flex items-center gap-3 text-sm">
                <span class="hidden text-muted-foreground sm:inline">{{ page.props.auth.user?.name }}</span>
                <Button size="sm" variant="outline" @click="router.post(route('logout'))">Log out</Button>
            </div>
        </header>
        <main class="mx-auto max-w-5xl space-y-6 p-4 sm:p-6"><slot /></main>
    </div>
</template>
