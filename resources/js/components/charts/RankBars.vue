<script setup lang="ts">
import { useI18n } from '@/lib/i18n';
import { codeLabel } from '@/lib/labels';
import { computed } from 'vue';

export interface Breakdown { title: string; kind: string; rows: { label: string; value: number }[] }
const props = defineProps<{ data: Breakdown }>();
const { t, n } = useI18n();

const show = (v: number) => (props.data.kind === 'money' ? `৳${n(Math.round(v / 100).toLocaleString('en-IN'))}` : n(v.toLocaleString('en-IN')));
const max = computed(() => Math.max(1, ...props.data.rows.map((r) => r.value)));
</script>

<template>
    <div class="space-y-2">
        <h3 class="text-sm font-medium">{{ t(data.title) }}</h3>
        <p v-if="!data.rows.length" class="text-sm text-muted-foreground">{{ t('Nothing in this period.') }}</p>
        <div v-for="r in data.rows" :key="r.label" class="space-y-1 text-sm">
            <div class="flex justify-between gap-2"><span class="truncate">{{ t(codeLabel(r.label)) }}</span><span class="shrink-0">{{ show(r.value) }}</span></div>
            <div class="h-2 rounded bg-muted"><div class="h-2 rounded bg-[#2a78d6] dark:bg-[#3987e5]" :style="{ width: `${(r.value * 100) / max}%` }" /></div>
        </div>
    </div>
</template>
