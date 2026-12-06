<script setup lang="ts">
import type { SharedData } from '@/types';
import { router, usePage } from '@inertiajs/vue3';

const page = usePage<SharedData>();

const options = [
    { code: 'bn', label: 'বাংলা' },
    { code: 'en', label: 'English' },
];

const pick = (code: string) => {
    // Many pages translate their titles and breadcrumbs once when they open, so the page is loaded again in the new language.
    if (code !== page.props.locale) router.post(route('language'), { locale: code }, { preserveScroll: true, onSuccess: () => window.location.reload() });
};
</script>

<template>
    <div class="inline-flex overflow-hidden rounded-md border text-xs" role="group" aria-label="Language">
        <button
            v-for="o in options"
            :key="o.code"
            type="button"
            class="px-2.5 py-1 transition-colors"
            :class="page.props.locale === o.code ? 'bg-primary text-primary-foreground' : 'bg-background text-muted-foreground hover:bg-muted'"
            :aria-pressed="page.props.locale === o.code"
            @click="pick(o.code)"
        >
            {{ o.label }}
        </button>
    </div>
</template>
