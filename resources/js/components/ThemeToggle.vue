<script setup lang="ts">
import { useAppearance } from '@/composables/useAppearance';
import { useI18n } from '@/lib/i18n';
import { Moon, Sun } from 'lucide-vue-next';
import { computed } from 'vue';

const { appearance, updateAppearance } = useAppearance();
const { t } = useI18n();
// 'system' follows the OS; one click picks the opposite of what is on screen now
const isDark = computed(() => appearance.value === 'dark' || (appearance.value === 'system' && typeof document !== 'undefined' && document.documentElement.classList.contains('dark')));
const flip = () => updateAppearance(isDark.value ? 'light' : 'dark');
</script>

<template>
    <button
        type="button"
        class="inline-flex size-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
        :aria-label="isDark ? t('Light mode') : t('Dark mode')"
        :title="isDark ? t('Light mode') : t('Dark mode')"
        @click="flip"
    >
        <Sun v-if="isDark" class="size-4" />
        <Moon v-else class="size-4" />
    </button>
</template>
