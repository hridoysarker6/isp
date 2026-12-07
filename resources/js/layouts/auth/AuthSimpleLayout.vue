<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import LanguageSwitch from '@/components/LanguageSwitch.vue';
import type { SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps<{
    title?: string;
    description?: string;
}>();

// An ISP's own logo and name on its sign-in and pay pages; central pages have neither.
const page = usePage<SharedData>();
const logo = computed(() => page.props.branding?.logo_url ?? null);
const isp = computed(() => page.props.branding?.display_name || page.props.tenant?.name || null);
</script>

<template>
    <div class="relative flex min-h-svh flex-col items-center justify-center gap-6 bg-background p-6 md:p-10">
        <div class="absolute right-4 top-4"><LanguageSwitch /></div>
        <div class="w-full max-w-sm">
            <div class="flex flex-col gap-8">
                <div class="flex flex-col items-center gap-4">
                    <Link :href="route('home')" class="flex flex-col items-center gap-2 font-medium">
                        <img v-if="logo" :src="logo" alt="" class="mb-1 h-14 max-w-48 object-contain" />
                        <div v-else class="mb-1 flex h-9 w-9 items-center justify-center rounded-md">
                            <AppLogoIcon class="size-9 fill-current text-[var(--foreground)] dark:text-white" />
                        </div>
                        <span v-if="isp" class="text-sm">{{ isp }}</span>
                        <span class="sr-only">{{ title }}</span>
                    </Link>
                    <div class="space-y-2 text-center">
                        <h1 class="text-xl font-medium">{{ title }}</h1>
                        <p class="text-center text-sm text-muted-foreground">{{ description }}</p>
                    </div>
                </div>
                <slot />
            </div>
        </div>
    </div>
</template>
