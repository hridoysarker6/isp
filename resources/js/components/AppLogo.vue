<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const page = usePage<SharedData>();
// An ISP may show its own name and logo (branding settings); otherwise its registered name.
const tenantName = computed(() => page.props.branding?.display_name || page.props.tenant?.name || page.props.name);
const logo = computed(() => page.props.branding?.logo_url ?? null);
</script>

<template>
    <div class="flex aspect-square size-8 items-center justify-center overflow-hidden rounded-md bg-sidebar-primary text-sidebar-primary-foreground">
        <img v-if="logo" :src="logo" alt="" class="size-8 object-contain" />
        <AppLogoIcon v-else class="size-5 fill-current text-white dark:text-black" />
    </div>
    <div class="ml-1 grid flex-1 text-left text-sm leading-tight">
        <span class="truncate font-semibold">{{ tenantName }}</span>
        <span class="truncate text-xs text-muted-foreground">{{ page.props.name }}</span>
    </div>
</template>
