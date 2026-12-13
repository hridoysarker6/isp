<script setup lang="ts">
import { useI18n } from '@/lib/i18n';
import { Link } from '@inertiajs/vue3';
import { ArrowDownRight, ArrowRight, ArrowUpRight } from 'lucide-vue-next';
import { computed, type Component } from 'vue';

type Tone = 'primary' | 'success' | 'warning' | 'info' | 'danger' | 'neutral';

const props = defineProps<{
    label: string;
    value: string;
    icon: Component;
    tone?: Tone;
    hint?: string;
    href?: string;
    /** change against a comparison period, in percent; shown as a small chip */
    trend?: number | null;
    trendLabel?: string;
}>();

// colour always comes with an icon and a label, never alone (docs/05 §৩.১)
const toneClass: Record<Tone, string> = {
    primary: 'bg-primary/10 text-primary',
    success: 'bg-success-soft text-success',
    warning: 'bg-warning-soft text-warning',
    info: 'bg-info-soft text-info',
    danger: 'bg-danger-soft text-destructive',
    neutral: 'bg-muted text-muted-foreground',
};
const chip = computed(() => toneClass[props.tone ?? 'primary']);
const { n } = useI18n();
const up = computed(() => (props.trend ?? 0) >= 0);
</script>

<template>
    <component
        :is="href ? Link : 'div'"
        :href="href"
        class="group relative flex flex-col gap-3 rounded-xl border bg-card p-4 shadow-sm transition"
        :class="href ? 'hover:-translate-y-0.5 hover:border-primary/40 hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring' : ''"
    >
        <div class="flex items-start justify-between gap-3">
            <p class="text-sm font-medium text-muted-foreground">{{ label }}</p>
            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg" :class="chip"><component :is="icon" class="size-[18px]" /></span>
        </div>
        <p class="text-2xl font-semibold tabular-nums tracking-tight sm:text-[1.7rem]">{{ value }}</p>
        <div class="flex min-h-5 flex-wrap items-center gap-2 text-xs text-muted-foreground">
            <span
                v-if="trend !== undefined && trend !== null"
                class="inline-flex items-center gap-0.5 rounded-full px-1.5 py-0.5 font-semibold"
                :class="up ? 'bg-success-soft text-success' : 'bg-danger-soft text-destructive'"
            >
                <component :is="up ? ArrowUpRight : ArrowDownRight" class="size-3" />{{ n(Math.abs(trend)) }}%
            </span>
            <span v-if="trendLabel">{{ trendLabel }}</span>
            <span v-if="hint">{{ hint }}</span>
            <ArrowRight v-if="href" class="ml-auto size-3.5 opacity-0 transition group-hover:translate-x-0.5 group-hover:opacity-100" />
        </div>
    </component>
</template>
