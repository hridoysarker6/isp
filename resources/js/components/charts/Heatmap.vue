<script setup lang="ts">
import { useI18n } from '@/lib/i18n';
import { computed, ref } from 'vue';

export interface Heat { title: string; days: string[]; values: number[][] }
const props = defineProps<{ data: Heat }>();
const { t, n } = useI18n();

const max = computed(() => Math.max(0, ...props.data.values.flat()));
// one hue, stronger means more; an empty hour stays grey
const shade = (v: number) => (v === 0 ? undefined : { backgroundColor: `rgb(42 120 214 / ${0.25 + (0.75 * v) / max.value})` });
const hovered = ref<{ d: number; h: number } | null>(null);
const hour = (h: number) => n(`${String(h).padStart(2, '0')}:00`);
</script>

<template>
    <figure class="space-y-2">
        <figcaption class="text-sm font-medium">{{ t(data.title) }}</figcaption>
        <p v-if="max === 0" class="text-sm text-muted-foreground">{{ t('Nothing in this period.') }}</p>
        <template v-else>
            <p class="h-5 text-xs" aria-live="polite">
                <template v-if="hovered">{{ t(data.days[hovered.d]) }} {{ hour(hovered.h) }}: {{ n(data.values[hovered.d][hovered.h]) }}</template>
                <span v-else class="text-muted-foreground">{{ t('Highest') }}: {{ n(max) }}</span>
            </p>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[36rem] table-fixed border-separate border-spacing-0.5 text-[10px]" @mouseleave="hovered = null">
                    <thead class="text-muted-foreground">
                        <tr>
                            <th class="w-20" />
                            <th v-for="h in 24" :key="h" class="font-normal">{{ (h - 1) % 3 === 0 ? n(h - 1) : '' }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(row, d) in data.values" :key="d">
                            <th class="pr-1 text-left font-normal text-muted-foreground">{{ t(data.days[d]) }}</th>
                            <td v-for="(v, h) in row" :key="h" class="h-6 rounded-sm bg-muted text-center" :class="v > max / 2 ? 'text-white' : ''" :style="shade(v)"
                                :title="`${t(data.days[d])} ${hour(h)}: ${n(v)}`" @mouseenter="hovered = { d, h }">
                                {{ v ? n(v) : '' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
    </figure>
</template>
