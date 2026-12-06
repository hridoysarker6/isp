<script setup lang="ts">
import { useBranding } from '@/composables/useBranding';
import AuthLayout from '@/layouts/auth/AuthSimpleLayout.vue';

useBranding();

defineProps<{
    title?: string;
    description?: string;
}>();
</script>

<template>
    <AuthLayout :title="title" :description="description">
        <slot />
    </AuthLayout>
</template>
