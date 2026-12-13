<script setup lang="ts">
import { useI18n } from '@/lib/i18n';
import { computed, ref } from 'vue';

export interface Chart { title: string; kind: string; names: string[]; points: { label: string; values: number[] }[] }
const props = defineProps<{ chart: Chart }>();
const { t, n } = useI18n();

// two series at most; the pair is checked for colour blindness in both themes
const colours = ['bg-[#2a78d6] dark:bg-[#3987e5]', 'bg-[#eb6834] dark:bg-[#d95926]'];
const show = (v: number) => (props.chart.kind === 'money' ? `৳${n(Math.round(v / 100).toLocaleString('en-IN'))}` : n(v.toLocaleString('en-IN')));
const max = computed(() => Math.max(1, ...props.chart.points.flatMap((p) => p.values)));
const height = (v: number) => (v <= 0 ? '0%' : `${Math.max(1, (v * 100) / max.value)}%`);
const empty = computed(() => props.chart.points.every((p) => p.values.every((v) => v === 0)));
// show about eight dates under the axis, whatever the range
const every = computed(() => Math.max(1, Math.ceil(props.chart.points.length / 8)));
const hovered = ref<number | null>(null);
const shown = computed(() => (hovered.value === null ? null : props.chart.points[hovered.value]));
</script>

<template>
    <figure class="space-y-2">
        <figcaption class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-sm font-medium">{{ t(chart.title) }}</span>
            <span v-if="chart.names.length > 1" class="flex gap-3 text-xs text-muted-foreground">
                <span v-for="(name, i) in chart.names" :key="name" class="flex items-center gap-1"><span class="size-2.5 rounded-sm" :class="colours[i]" />{{ t(name) }}</span>
            </span>
        </figcaption>
        <p v-if="empty" class="text-sm text-muted-foreground">{{ t('Nothing in this period.') }}</p>
        <template v-else>
            <p class="h-5 text-xs" aria-live="polite">
                <template v-if="shown">
                    <span class="font-medium">{{ n(shown.label) }}</span>
                    <span v-for="(v, i) in shown.values" :key="i" class="ml-3">{{ t(chart.names[i]) }}: {{ show(v) }}</span>
                </template>
                <span v-else class="text-muted-foreground">{{ t('Highest') }}: {{ show(max) }}</span>
            </p>
            <div class="flex h-40 items-end gap-0.5 border-b border-t border-dashed" @mouseleave="hovered = null">
                <button v-for="(p, i) in chart.points" :key="p.label" type="button" class="flex h-full min-w-0 flex-1 items-end justify-center gap-0.5 rounded-sm"
                    :class="hovered === i ? 'bg-muted' : ''" :aria-label="`${p.label} ${p.values.map((v, k) => `${t(chart.names[k])} ${show(v)}`).join(', ')}`"
                    @mouseenter="hovered = i" @focus="hovered = i" @click="hovered = i">
                    <span v-for="(v, k) in p.values" :key="k" class="w-full max-w-6 rounded-t" :class="colours[k]" :style="{ height: height(v) }" />
                </button>
            </div>
            <div class="flex gap-0.5 text-[10px] text-muted-foreground">
                <span v-for="(p, i) in chart.points" :key="p.label" class="min-w-0 flex-1 overflow-visible whitespace-nowrap text-center">{{ i % every === 0 ? n(p.label) : '' }}</span>
            </div>
        </template>
    </figure>
</template>
