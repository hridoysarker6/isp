<script setup lang="ts">
import LanguageSwitch from '@/components/LanguageSwitch.vue';
import { useBranding } from '@/composables/useBranding';
import { useI18n } from '@/lib/i18n';
import type { SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ArrowDown, ArrowRight, Clock, Facebook, LayoutDashboard, LogIn, Mail, MapPin, MessageCircle, Phone } from 'lucide-vue-next';
import { computed } from 'vue';

interface Package { id: number; name: string; type: string; speed_down_kbps: number; speed_up_kbps: number; price_minor: number; validity_days: number | null }
interface Site {
    slogan: string; about: string; price_note: string; services: { title: string; description: string }[];
    phone: string; whatsapp: string; email: string; address: string; hours: string; facebook: string; packages: Package[];
}
const props = defineProps<{ site: Site; signedIn: boolean }>();

useBranding();
const { t, n } = useI18n();
const page = usePage<SharedData>();
const name = computed(() => page.props.branding?.display_name || page.props.tenant?.name || '');
const logo = computed(() => page.props.branding?.logo_url ?? null);

const mbps = (kbps: number) => n(Number((kbps / 1000).toFixed(1)));
const taka = (minor: number) => `৳${n(Math.round(minor / 100).toLocaleString('en-IN'))}`;
const period = (p: Package) => (p.validity_days ? t(':days days', { days: n(p.validity_days) }) : t('month'));

const tel = computed(() => `tel:${props.site.phone.replace(/[^0-9+]/g, '')}`);
// wa.me wants the country code and digits only
const whatsapp = computed(() => {
    const digits = props.site.whatsapp.replace(/\D/g, '');
    return `https://wa.me/${digits.startsWith('0') ? `88${digits}` : digits}`;
});
// "Get this package" opens a chat that already names it, else a call, else the contact block
const order = (p: Package) => (props.site.whatsapp ? `${whatsapp.value}?text=${encodeURIComponent(p.name)}` : props.site.phone ? tel.value : '#contact');

const cheapest = computed(() => (props.site.packages.length ? Math.min(...props.site.packages.map((p) => p.price_minor)) : null));
const fastest = computed(() => (props.site.packages.length ? Math.max(...props.site.packages.map((p) => p.speed_down_kbps)) : null));
const hasContact = computed(() => [props.site.phone, props.site.whatsapp, props.site.email, props.site.address, props.site.hours, props.site.facebook].some(Boolean));
const hasSummary = computed(() => cheapest.value !== null || !!props.site.phone || !!props.site.hours);
const sections = computed(() => [
    { id: 'packages', label: t('Packages'), show: props.site.packages.length > 0 },
    { id: 'services', label: t('Services'), show: props.site.services.length > 0 },
    { id: 'contact', label: t('Contact'), show: hasContact.value },
].filter((s) => s.show));

// four across only when it divides evenly, so no card is left alone on a row
const columns = computed(() => (props.site.packages.length % 4 === 0 ? 'lg:grid-cols-4' : 'lg:grid-cols-3'));
const year = new Date().getFullYear();
</script>

<template>
    <Head :title="name" />
    <div class="min-h-svh bg-background text-foreground">
        <header class="sticky top-0 z-20 border-b bg-card/90 backdrop-blur">
            <div class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-3 px-4 sm:px-6">
                <a href="#top" class="flex min-w-0 items-center gap-3">
                    <img v-if="logo" :src="logo" alt="" class="h-9 max-w-32 shrink-0 object-contain" />
                    <span v-else class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary font-semibold text-primary-foreground">{{ name.charAt(0) }}</span>
                    <span class="truncate font-semibold" :class="logo ? 'hidden sm:inline' : ''">{{ name }}</span>
                </a>
                <nav class="hidden items-center gap-8 text-sm text-muted-foreground md:flex">
                    <a v-for="s in sections" :key="s.id" :href="`#${s.id}`" class="transition-colors hover:text-foreground">{{ s.label }}</a>
                </nav>
                <div class="flex shrink-0 items-center gap-2 sm:gap-3">
                    <LanguageSwitch />
                    <Link
                        :href="signedIn ? route('dashboard') : route('login')"
                        :aria-label="signedIn ? t('Dashboard') : t('Staff sign in')"
                        class="inline-flex h-9 items-center gap-2 rounded-lg border px-2.5 text-sm font-medium transition-colors hover:bg-muted sm:px-3"
                    >
                        <component :is="signedIn ? LayoutDashboard : LogIn" class="size-4" />
                        <span class="hidden sm:inline">{{ signedIn ? t('Dashboard') : t('Staff sign in') }}</span>
                    </Link>
                </div>
            </div>
        </header>

        <main id="top">
            <section class="relative isolate overflow-hidden bg-slate-950 text-white">
                <div aria-hidden="true" class="absolute inset-0 -z-10 bg-[radial-gradient(60rem_32rem_at_85%_-10%,hsl(var(--primary)/0.55),transparent_70%),radial-gradient(40rem_24rem_at_-10%_110%,hsl(var(--primary)/0.3),transparent_70%)]" />
                <div aria-hidden="true" class="absolute inset-0 -z-10 bg-[linear-gradient(to_right,rgba(255,255,255,0.05)_1px,transparent_1px),linear-gradient(to_bottom,rgba(255,255,255,0.05)_1px,transparent_1px)] bg-[size:56px_56px] [mask-image:linear-gradient(to_bottom,black,transparent)]" />

                <div class="mx-auto grid max-w-6xl items-center gap-12 px-4 py-16 sm:px-6 sm:py-24" :class="hasSummary ? 'lg:grid-cols-[1.5fr_1fr]' : ''">
                    <div>
                        <p class="flex items-center gap-3 text-sm font-medium text-white/70"><span class="h-px w-8 bg-white/40" />{{ name }}</p>
                        <h1 class="mt-5 text-balance text-4xl font-bold leading-[1.25] sm:text-5xl sm:leading-[1.2]">{{ site.slogan || name }}</h1>
                        <p v-if="site.about" class="mt-5 max-w-xl whitespace-pre-line text-base leading-relaxed text-white/70 sm:text-lg">{{ site.about }}</p>
                        <div class="mt-9 flex flex-col gap-3 sm:flex-row">
                            <a v-if="site.packages.length" href="#packages" class="inline-flex h-12 items-center justify-center gap-2 rounded-lg bg-white px-6 text-sm font-semibold text-slate-950 transition-colors hover:bg-white/90">
                                {{ t('See packages') }}<ArrowDown class="size-4" />
                            </a>
                            <a v-if="site.phone" :href="tel" class="inline-flex h-12 items-center justify-center gap-2 rounded-lg border border-white/25 px-6 text-sm font-semibold transition-colors hover:bg-white/10">
                                <Phone class="size-4" />{{ t('Call us') }}
                            </a>
                        </div>
                    </div>

                    <dl v-if="hasSummary" class="divide-y divide-white/10 rounded-2xl border border-white/10 bg-white/[0.06] px-6 backdrop-blur">
                        <div v-if="cheapest !== null" class="py-5">
                            <dt class="text-sm text-white/60">{{ t('Packages start from') }}</dt>
                            <dd class="mt-1 text-3xl font-bold tabular-nums">{{ taka(cheapest) }}</dd>
                        </div>
                        <div v-if="fastest !== null" class="py-5">
                            <dt class="text-sm text-white/60">{{ t('Speed up to') }}</dt>
                            <dd class="mt-1 text-3xl font-bold tabular-nums">{{ mbps(fastest) }} <span class="text-base font-medium text-white/60">Mbps</span></dd>
                        </div>
                        <div v-if="site.phone" class="py-5">
                            <dt class="text-sm text-white/60">{{ t('Hotline') }}</dt>
                            <dd class="mt-1 text-xl font-semibold tabular-nums"><a :href="tel" class="hover:underline">{{ site.phone }}</a></dd>
                            <dd v-if="site.hours" class="mt-1 text-sm text-white/60">{{ site.hours }}</dd>
                        </div>
                        <div v-else-if="site.hours" class="py-5">
                            <dt class="text-sm text-white/60">{{ t('Office hours') }}</dt>
                            <dd class="mt-1 font-semibold">{{ site.hours }}</dd>
                        </div>
                    </dl>
                </div>
            </section>

            <section v-if="site.packages.length" id="packages" class="scroll-mt-16">
                <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6 sm:py-20">
                    <h2 class="text-2xl font-bold sm:text-3xl">{{ t('Our packages') }}</h2>
                    <p class="mt-2 text-muted-foreground">{{ t('Choose the speed that fits your home or office.') }}</p>

                    <div class="mt-10 grid gap-5 sm:grid-cols-2" :class="columns">
                        <article v-for="p in site.packages" :key="p.id" class="group flex flex-col rounded-2xl border bg-card p-6 transition hover:border-primary/60 hover:shadow-lg">
                            <h3 class="text-sm font-medium text-muted-foreground">{{ p.name }}</h3>
                            <p class="mt-4 flex items-baseline gap-1.5">
                                <span class="text-4xl font-bold tabular-nums">{{ mbps(p.speed_down_kbps) }}</span>
                                <span class="text-sm font-medium text-muted-foreground">Mbps</span>
                            </p>
                            <p class="mt-1 text-sm text-muted-foreground">{{ t('Upload') }} {{ mbps(p.speed_up_kbps) }} Mbps</p>
                            <p class="mt-5 flex items-baseline gap-1 border-t pt-5">
                                <span class="text-2xl font-bold tabular-nums">{{ taka(p.price_minor) }}</span>
                                <span class="text-sm text-muted-foreground">/ {{ period(p) }}</span>
                            </p>
                            <a
                                :href="order(p)"
                                :target="site.whatsapp ? '_blank' : undefined"
                                rel="noopener"
                                class="mt-5 inline-flex h-11 items-center justify-center gap-2 rounded-lg border border-primary/40 text-sm font-semibold text-primary transition-colors group-hover:border-primary group-hover:bg-primary group-hover:text-primary-foreground"
                            >
                                {{ t('Get this package') }}<ArrowRight class="size-4" />
                            </a>
                        </article>
                    </div>
                    <p v-if="site.price_note" class="mt-6 text-sm text-muted-foreground">{{ site.price_note }}</p>
                </div>
            </section>

            <section v-if="site.services.length" id="services" class="scroll-mt-16 border-t bg-card">
                <div class="mx-auto grid max-w-6xl gap-10 px-4 py-16 sm:px-6 sm:py-20 lg:grid-cols-[1fr_2fr]">
                    <div>
                        <h2 class="text-2xl font-bold sm:text-3xl">{{ t('Our services') }}</h2>
                        <p class="mt-2 text-muted-foreground">{{ t('What you get along with your connection.') }}</p>
                    </div>
                    <ul class="grid gap-x-10 sm:grid-cols-2">
                        <li v-for="(s, i) in site.services" :key="i" class="border-t py-6">
                            <span class="block h-1 w-8 rounded-full bg-primary" />
                            <h3 class="mt-4 font-semibold">{{ s.title }}</h3>
                            <p v-if="s.description" class="mt-1.5 text-sm leading-relaxed text-muted-foreground">{{ s.description }}</p>
                        </li>
                    </ul>
                </div>
            </section>

            <section v-if="hasContact" id="contact" class="scroll-mt-16 bg-slate-950 text-white">
                <div class="mx-auto grid max-w-6xl gap-12 px-4 py-16 sm:px-6 sm:py-20 lg:grid-cols-2">
                    <div>
                        <h2 class="text-2xl font-bold sm:text-3xl">{{ t('Want a new connection?') }}</h2>
                        <p class="mt-3 max-w-md text-white/70">{{ t('Call or message us. We will tell you whether our line reaches your address.') }}</p>
                        <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                            <a v-if="site.phone" :href="tel" class="inline-flex h-12 items-center justify-center gap-2 rounded-lg bg-white px-6 text-sm font-semibold text-slate-950 transition-colors hover:bg-white/90">
                                <Phone class="size-4" />{{ site.phone }}
                            </a>
                            <a v-if="site.whatsapp" :href="whatsapp" target="_blank" rel="noopener" class="inline-flex h-12 items-center justify-center gap-2 rounded-lg border border-white/25 px-6 text-sm font-semibold transition-colors hover:bg-white/10">
                                <MessageCircle class="size-4" />WhatsApp
                            </a>
                        </div>
                    </div>
                    <ul class="space-y-5 text-sm lg:justify-self-end">
                        <li v-if="site.address" class="flex gap-4"><MapPin class="mt-0.5 size-5 shrink-0 text-white/50" /><div><p class="text-white/50">{{ t('Address') }}</p><p class="mt-0.5 whitespace-pre-line">{{ site.address }}</p></div></li>
                        <li v-if="site.hours" class="flex gap-4"><Clock class="mt-0.5 size-5 shrink-0 text-white/50" /><div><p class="text-white/50">{{ t('Office hours') }}</p><p class="mt-0.5">{{ site.hours }}</p></div></li>
                        <li v-if="site.email" class="flex gap-4"><Mail class="mt-0.5 size-5 shrink-0 text-white/50" /><div class="min-w-0"><p class="text-white/50">{{ t('Email') }}</p><a :href="`mailto:${site.email}`" class="mt-0.5 block break-all hover:underline">{{ site.email }}</a></div></li>
                        <li v-if="site.facebook" class="flex gap-4"><Facebook class="mt-0.5 size-5 shrink-0 text-white/50" /><div class="min-w-0"><p class="text-white/50">Facebook</p><a :href="site.facebook" target="_blank" rel="noopener" class="mt-0.5 block break-all hover:underline">{{ site.facebook }}</a></div></li>
                    </ul>
                </div>
            </section>
        </main>

        <footer class="border-t border-white/10 bg-slate-950 text-white/50">
            <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-2 px-4 py-6 text-sm sm:px-6">
                <p>© {{ n(year) }} {{ name }}</p>
                <Link :href="signedIn ? route('dashboard') : route('login')" class="hover:text-white">{{ signedIn ? t('Dashboard') : t('Staff sign in') }}</Link>
            </div>
        </footer>
    </div>
</template>
