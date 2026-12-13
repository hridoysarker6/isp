<script setup lang="ts">
import { localizeDigits, useI18n } from '@/lib/i18n';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { CloudSun, Moon, Sun, Sunrise, Sunset } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

defineProps<{
    name: string;
    subtitle?: string | null;
}>();

const page = usePage<SharedData>();
const { t } = useI18n();
const tz = computed(() => String(page.props.timezone ?? 'Asia/Dhaka'));
const bn = computed(() => page.props.locale === 'bn');
const numerals = computed(() => String(page.props.numerals ?? 'en'));

// ticks every second; stopped when the page goes away
const now = ref(new Date());
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => (timer = setInterval(() => (now.value = new Date()), 1000)));
onBeforeUnmount(() => clearInterval(timer));

const part = (opts: Intl.DateTimeFormatOptions, locale = bn.value ? 'bn-BD' : 'en-GB') => {
    const text = new Intl.DateTimeFormat(locale, { timeZone: tz.value, ...opts }).format(now.value);
    // the browser picks digits by language; the ISP's numeral setting decides
    return localizeDigits(text.replace(/[০-৯]/g, (c) => String('০১২৩৪৫৬৭৮৯'.indexOf(c))), numerals.value);
};
const hour = computed(() => Number(new Intl.DateTimeFormat('en-GB', { timeZone: tz.value, hour: '2-digit', hourCycle: 'h23' }).format(now.value)));

const clock = computed(() => part({ hour: 'numeric', minute: '2-digit', hour12: true }, 'en-US').replace(/\s?[AP]M$/i, ''));
// seconds are the same in every timezone
const seconds = computed(() => localizeDigits(String(now.value.getSeconds()).padStart(2, '0'), numerals.value));
const meridiem = computed(() => {
    const h = hour.value;
    if (!bn.value) return h < 12 ? 'AM' : 'PM';
    return h < 4 ? 'রাত' : h < 6 ? 'ভোর' : h < 12 ? 'সকাল' : h < 16 ? 'দুপুর' : h < 18 ? 'বিকাল' : h < 20 ? 'সন্ধ্যা' : 'রাত';
});
const weekday = computed(() => part({ weekday: 'long' }));
const date = computed(() => part({ day: 'numeric', month: 'long', year: 'numeric' }));

const greeting = computed(() => {
    const h = hour.value;
    if (h >= 5 && h < 12) return { text: t('Good morning'), icon: Sunrise };
    if (h >= 12 && h < 16) return { text: t('Good afternoon'), icon: Sun };
    if (h >= 16 && h < 18) return { text: t('Good afternoon'), icon: CloudSun };
    if (h >= 18 && h < 20) return { text: t('Good evening'), icon: Sunset };
    return { text: t('Good evening'), icon: Moon };
});

/**
 * The Bangla calendar date as used in Bangladesh (revised 2019): 1 Boishakh is 14 April; the first six months have
 * 31 days, Falgun 29 (30 in a Gregorian leap year), the rest 30.
 */
const BN_MONTHS = ['বৈশাখ', 'জ্যৈষ্ঠ', 'আষাঢ়', 'শ্রাবণ', 'ভাদ্র', 'আশ্বিন', 'কার্তিক', 'অগ্রহায়ণ', 'পৌষ', 'মাঘ', 'ফাল্গুন', 'চৈত্র'];
const banglaDate = computed(() => {
    const [y, m, d] = new Intl.DateTimeFormat('en-CA', { timeZone: tz.value }).format(now.value).split('-').map(Number);
    const today = Date.UTC(y, m - 1, d);
    const startYear = today >= Date.UTC(y, 3, 14) ? y : y - 1;
    const leap = (yr: number) => (yr % 4 === 0 && yr % 100 !== 0) || yr % 400 === 0;
    const lengths = [31, 31, 31, 31, 31, 31, 30, 30, 30, 30, leap(startYear + 1) ? 30 : 29, 30];
    let days = Math.round((today - Date.UTC(startYear, 3, 14)) / 86_400_000);
    let month = 0;
    while (month < 11 && days >= lengths[month]) days -= lengths[month++];
    return localizeDigits(`${days + 1} ${BN_MONTHS[month]} ${startYear - 593} বঙ্গাব্দ`, 'bn');
});
</script>

<template>
    <section class="relative isolate overflow-hidden rounded-2xl bg-primary text-primary-foreground shadow-sm">
        <!-- soft light shapes; decoration only -->
        <div aria-hidden="true" class="absolute inset-0 -z-10 bg-[radial-gradient(40rem_20rem_at_100%_0%,rgb(255_255_255/0.18),transparent_60%),radial-gradient(30rem_18rem_at_0%_120%,rgb(0_0_0/0.18),transparent_60%)]" />
        <div aria-hidden="true" class="absolute -right-16 -top-16 -z-10 size-64 rounded-full border border-white/10" />
        <div aria-hidden="true" class="absolute -right-4 -top-4 -z-10 size-40 rounded-full border border-white/10" />

        <div class="flex flex-col gap-6 p-5 sm:p-7 lg:flex-row lg:items-center lg:justify-between">
            <div class="min-w-0">
                <p class="flex items-center gap-2 text-sm font-medium opacity-90">
                    <component :is="greeting.icon" class="size-4" />{{ greeting.text }}
                </p>
                <h1 class="mt-1.5 truncate text-2xl font-semibold tracking-tight sm:text-3xl">{{ t('Welcome, :name', { name }) }}</h1>
                <p v-if="subtitle" class="mt-1 text-sm opacity-80">{{ subtitle }}</p>
                <div v-if="$slots.default" class="mt-5 flex flex-wrap gap-2">
                    <slot />
                </div>
            </div>

            <div class="shrink-0 rounded-xl bg-white/10 p-4 ring-1 ring-white/15 backdrop-blur-sm sm:min-w-64 lg:text-right">
                <p class="text-xs font-medium uppercase tracking-wider opacity-80">{{ t('Time now') }}</p>
                <p class="mt-1 flex items-baseline gap-1.5 tabular-nums lg:justify-end" aria-live="off">
                    <span class="text-4xl font-semibold tracking-tight">{{ clock }}</span>
                    <span class="text-lg opacity-70">:{{ seconds }}</span>
                    <span class="ml-1 text-sm font-medium opacity-90">{{ meridiem }}</span>
                </p>
                <p class="mt-2 text-sm font-medium">{{ weekday }}, {{ date }}</p>
                <p class="text-xs opacity-80">{{ banglaDate }}</p>
            </div>
        </div>
    </section>
</template>
