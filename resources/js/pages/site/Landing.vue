<script setup lang="ts">
import LanguageSwitch from '@/components/LanguageSwitch.vue';
import { useBranding } from '@/composables/useBranding';
import { useI18n } from '@/lib/i18n';
import type { SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    ArrowRight,
    BadgeCheck,
    Headphones,
    Search,
    ShieldCheck,
    Sparkles,
    Zap,
    Check,
    ChevronDown,
    Clock,
    Download,
    ExternalLink,
    Facebook,
    Film,
    Gamepad2,
    LayoutDashboard,
    LogIn,
    Magnet,
    Mail,
    MapPin,
    Menu,
    MessageCircle,
    Phone,
    Receipt,
    Server,
    Star,
    Tv,
    Wifi,
    Wrench,
    X,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, type Component } from 'vue';

interface Package {
    id: number;
    name: string;
    type: string;
    speed_down_kbps: number;
    speed_up_kbps: number;
    price_minor: number;
    validity_days: number | null;
}
interface LocalLink {
    title: string;
    url: string;
    kind: string;
}
interface Site {
    slogan: string;
    about: string;
    price_note: string;
    services: { title: string; description: string }[];
    phone: string;
    whatsapp: string;
    email: string;
    address: string;
    hours: string;
    facebook: string;
    packages: Package[];
    featured_package: number | null;
    areas: string[];
    local_links: LocalLink[];
    faqs: { question: string; answer: string }[];
}
const props = defineProps<{ site: Site; signedIn: boolean }>();

useBranding();
const { t, n } = useI18n();
const page = usePage<SharedData>();
const name = computed(() => page.props.branding?.display_name || page.props.tenant?.name || '');
const logo = computed(() => page.props.branding?.logo_url ?? null);
const menuOpen = ref(false);

const mbps = (kbps: number) => n(Number((kbps / 1000).toFixed(1)));
const taka = (minor: number) => `৳${n(Math.round(minor / 100).toLocaleString('en-IN'))}`;
const period = (p: Package) => (p.validity_days ? t(':days days', { days: n(p.validity_days) }) : t('month'));

const tel = computed(() => `tel:${props.site.phone.replace(/[^0-9+]/g, '')}`);
// wa.me wants the country code and digits only
const whatsapp = computed(() => {
    const digits = props.site.whatsapp.replace(/\D/g, '');
    return `https://wa.me/${digits.startsWith('0') ? `88${digits}` : digits}`;
});
const canReach = computed(() => !!props.site.whatsapp || !!props.site.phone);
// a chat that already says what the visitor wants, else a call, else the contact block
const ask = (text: string) =>
    props.site.whatsapp ? `${whatsapp.value}?text=${encodeURIComponent(text)}` : props.site.phone ? tel.value : '#contact';
const external = computed(() => (props.site.whatsapp ? '_blank' : undefined));
const order = (p: Package) => ask(t('I want the :name package.', { name: p.name }));

// a rough guide for people who do not think in Mbps
const fitsFor = (kbps: number) =>
    kbps <= 10_000
        ? t('Browsing and video calls')
        : kbps <= 30_000
          ? t('HD video on 2–4 devices')
          : kbps <= 60_000
            ? t('A whole family streaming at once')
            : t('Big downloads, gaming and many devices');

// home lines and office lines are shown apart when the ISP sells both
const groupOf = (type: string): string => (type === 'corporate' ? 'business' : type === 'hotspot' ? 'hotspot' : 'home');
const groupLabel = (g: string) => (g === 'business' ? t('For business') : g === 'hotspot' ? t('Hotspot') : t('For home'));
const groups = computed(() => [...new Set(props.site.packages.map((p) => groupOf(p.type)))]);
const group = ref<string | null>(null);
const activeGroup = computed(() => (group.value && groups.value.includes(group.value) ? group.value : groups.value[0]));
const shownPackages = computed(() =>
    groups.value.length > 1 ? props.site.packages.filter((p) => groupOf(p.type) === activeGroup.value) : props.site.packages,
);
const columns = computed(() => (shownPackages.value.length % 4 === 0 ? 'lg:grid-cols-4' : 'lg:grid-cols-3'));

const cheapest = computed(() => (props.site.packages.length ? Math.min(...props.site.packages.map((p) => p.price_minor)) : null));
const fastest = computed(() => (props.site.packages.length ? Math.max(...props.site.packages.map((p) => p.speed_down_kbps)) : null));
const hasContact = computed(() =>
    [props.site.phone, props.site.whatsapp, props.site.email, props.site.address, props.site.hours, props.site.facebook].some(Boolean),
);

const linkKinds = computed<Record<string, { label: string; icon: Component }>>(() => ({
    live_tv: { label: t('Live TV'), icon: Tv },
    movie: { label: t('Movies'), icon: Film },
    ftp: { label: t('FTP server'), icon: Server },
    torrent: { label: t('Torrent'), icon: Magnet },
    game: { label: t('Games'), icon: Gamepad2 },
    other: { label: t('Others'), icon: Download },
}));
const linkGroups = computed(() =>
    Object.entries(linkKinds.value)
        .map(([kind, meta]) => ({ kind, ...meta, links: props.site.local_links.filter((l) => l.kind === kind) }))
        .filter((g) => g.links.length > 0),
);
const host = (url: string) => {
    try {
        return new URL(url).host;
    } catch {
        return url;
    }
};

const sections = computed(() =>
    [
        { id: 'packages', label: t('Packages'), show: props.site.packages.length > 0 },
        { id: 'entertainment', label: t('Entertainment'), show: props.site.local_links.length > 0 },
        { id: 'coverage', label: t('Coverage'), show: props.site.areas.length > 0 },
        { id: 'services', label: t('Services'), show: props.site.services.length > 0 },
        { id: 'faq', label: t('FAQ'), show: props.site.faqs.length > 0 },
        { id: 'contact', label: t('Contact'), show: hasContact.value },
    ].filter((s) => s.show),
);

// "I want to…": the first thing a visitor came for, one tap away
const intents = computed(() =>
    [
        { label: t('A new connection'), href: props.site.packages.length ? '#packages' : ask(t('I want a new connection.')), icon: Wifi, show: true },
        { label: t('Pay my bill'), href: ask(t('I want to pay my bill. My customer ID is:')), icon: Receipt, show: canReach.value },
        { label: t('Report a line problem'), href: ask(t('My line has a problem. My customer ID is:')), icon: Wrench, show: canReach.value },
        { label: t('Is my area covered?'), href: '#coverage', icon: MapPin, show: props.site.areas.length > 0 },
    ].filter((i) => i.show),
);
const opensChat = (href: string) => href.startsWith('https://wa.me/');

const year = new Date().getFullYear();

// the header turns solid once the visitor scrolls past the hero top
const scrolled = ref(false);
const onScroll = () => (scrolled.value = window.scrollY > 24);
onMounted(() => {
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
});
onBeforeUnmount(() => window.removeEventListener('scroll', onScroll));

// "is my area covered?": type a few letters, see the answer at once
const areaQuery = ref('');
const areaMatches = computed(() => {
    const q = areaQuery.value.trim().toLowerCase();
    return q === '' ? props.site.areas : props.site.areas.filter((a) => a.toLowerCase().includes(q));
});

// one icon per service card, in turn; the ISP writes the text
const serviceIcons: Component[] = [Zap, Headphones, ShieldCheck, Server, Wifi, BadgeCheck];

// the gauge in the hero shows the fastest package on a 100 Mbps scale (a full arc above that)
const gauge = computed(() => Math.min(1, (fastest.value ?? 0) / 100_000));
const featured = computed(() => props.site.packages.find((p) => p.id === props.site.featured_package) ?? null);
</script>

<template>
    <Head :title="name" />
    <div class="min-h-svh bg-background pb-16 text-foreground md:pb-0">
        <!-- floating glass header: clear over the dark hero, solid once scrolled -->
        <header class="fixed inset-x-0 top-0 z-40 px-3 pt-3 sm:px-6">
            <div
                class="mx-auto flex h-14 max-w-6xl items-center justify-between gap-3 rounded-2xl border px-3 transition-all duration-300 sm:px-4"
                :class="
                    scrolled || menuOpen
                        ? 'border-border bg-background/85 text-foreground shadow-lg shadow-black/5 backdrop-blur-xl'
                        : 'border-white/10 bg-white/5 text-white backdrop-blur-md'
                "
            >
                <a href="#top" class="flex min-w-0 items-center gap-2.5">
                    <img v-if="logo" :src="logo" alt="" class="h-8 max-w-28 shrink-0 rounded-md object-contain" />
                    <span v-else class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary text-sm font-bold text-primary-foreground">{{
                        name.charAt(0)
                    }}</span>
                    <span v-if="!logo" class="truncate font-semibold">{{ name }}</span>
                </a>
                <nav class="hidden items-center gap-1 text-sm lg:flex">
                    <a
                        v-for="s in sections"
                        :key="s.id"
                        :href="`#${s.id}`"
                        class="rounded-lg px-3 py-1.5 transition-colors"
                        :class="scrolled ? 'text-muted-foreground hover:bg-muted hover:text-foreground' : 'text-white/75 hover:bg-white/10 hover:text-white'"
                        >{{ s.label }}</a
                    >
                </nav>
                <div class="flex shrink-0 items-center gap-2">
                    <LanguageSwitch class="hidden sm:inline-flex" />
                    <Link
                        :href="signedIn ? route('dashboard') : route('login')"
                        :aria-label="signedIn ? t('Dashboard') : t('Staff sign in')"
                        class="hidden size-9 items-center justify-center rounded-lg transition-colors md:inline-flex xl:w-auto xl:gap-2 xl:px-3"
                        :class="scrolled ? 'hover:bg-muted' : 'hover:bg-white/10'"
                    >
                        <component :is="signedIn ? LayoutDashboard : LogIn" class="size-4" />
                        <span class="hidden text-sm font-medium xl:inline">{{ signedIn ? t('Dashboard') : t('Staff sign in') }}</span>
                    </Link>
                    <a
                        v-if="site.phone"
                        :href="tel"
                        class="hidden h-9 items-center gap-2 rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground shadow-sm transition hover:brightness-110 sm:inline-flex"
                    >
                        <Phone class="size-4" />{{ t('Call') }}
                    </a>
                    <button
                        type="button"
                        class="inline-flex size-9 items-center justify-center rounded-lg border transition lg:hidden"
                        :class="scrolled || menuOpen ? 'border-border' : 'border-white/20'"
                        :aria-label="t('Menu')"
                        :aria-expanded="menuOpen"
                        @click="menuOpen = !menuOpen"
                    >
                        <component :is="menuOpen ? X : Menu" class="size-4" />
                    </button>
                </div>
            </div>
            <nav v-if="menuOpen" class="mx-auto mt-2 max-w-6xl rounded-2xl border bg-background/95 p-2 shadow-xl backdrop-blur-xl lg:hidden">
                <a
                    v-for="s in sections"
                    :key="s.id"
                    :href="`#${s.id}`"
                    class="block rounded-xl px-4 py-3 text-sm font-medium hover:bg-muted"
                    @click="menuOpen = false"
                    >{{ s.label }}</a
                >
                <div class="mt-1 flex items-center justify-between gap-2 border-t px-2 pt-3">
                    <LanguageSwitch />
                    <Link :href="signedIn ? route('dashboard') : route('login')" class="rounded-lg px-3 py-2 text-sm text-muted-foreground hover:bg-muted">{{
                        signedIn ? t('Dashboard') : t('Staff sign in')
                    }}</Link>
                </div>
            </nav>
        </header>

        <main id="top">
            <!-- hero: dark, with the accent as glowing light; one promise, the hotline, and a live-looking speed card -->
            <section class="relative isolate overflow-hidden bg-slate-950 text-white">
                <div aria-hidden="true" class="absolute inset-0 -z-10">
                    <div class="absolute -left-40 -top-40 size-[36rem] rounded-full bg-primary/40 blur-3xl" />
                    <div class="absolute -bottom-48 right-0 size-[32rem] rounded-full bg-primary/25 blur-3xl" />
                    <div
                        class="absolute inset-0 opacity-[0.07] [background-image:linear-gradient(white_1px,transparent_1px),linear-gradient(90deg,white_1px,transparent_1px)] [background-size:48px_48px] [mask-image:radial-gradient(ellipse_at_center,black_30%,transparent_75%)]"
                    />
                </div>

                <div class="mx-auto grid max-w-6xl items-center gap-12 px-4 pb-20 pt-32 sm:px-6 sm:pb-28 sm:pt-40 lg:grid-cols-[1.15fr_1fr]">
                    <div>
                        <p class="inline-flex items-center gap-2 rounded-full border border-white/15 bg-white/5 px-3 py-1 text-xs font-medium text-white/85 backdrop-blur">
                            <Sparkles class="size-3.5 text-primary" />
                            <span>{{ name }}</span>
                            <template v-if="site.local_links.length"><span class="text-white/30">·</span>{{ t('BDIX servers included') }}</template>
                        </p>
                        <h1 class="mt-6 text-balance text-4xl font-extrabold leading-[1.2] tracking-tight sm:text-6xl sm:leading-[1.1]">
                            <span class="bg-gradient-to-br from-white via-white to-white/60 bg-clip-text text-transparent">{{ site.slogan || name }}</span>
                        </h1>
                        <p v-if="site.about" class="mt-6 max-w-xl whitespace-pre-line text-base leading-relaxed text-white/70 sm:text-lg">{{ site.about }}</p>

                        <div class="mt-9 flex flex-col gap-3 sm:flex-row sm:items-center">
                            <a
                                v-if="site.packages.length"
                                href="#packages"
                                class="group inline-flex h-12 items-center justify-center gap-2 whitespace-nowrap rounded-xl bg-primary px-6 text-sm font-semibold text-primary-foreground shadow-lg shadow-primary/30 transition hover:brightness-110"
                            >
                                {{ t('See packages') }}<ArrowRight class="size-4 transition group-hover:translate-x-0.5" />
                            </a>
                            <a
                                v-if="site.phone"
                                :href="tel"
                                class="inline-flex h-12 items-center justify-center gap-2.5 whitespace-nowrap rounded-xl border border-white/15 bg-white/5 px-5 text-sm font-semibold backdrop-blur transition hover:bg-white/10"
                            >
                                <Phone class="size-4" /><span class="tabular-nums">{{ site.phone }}</span>
                            </a>
                            <a
                                v-if="site.whatsapp"
                                :href="whatsapp"
                                target="_blank"
                                rel="noopener"
                                class="inline-flex h-12 items-center justify-center gap-2 whitespace-nowrap rounded-xl px-4 text-sm font-semibold text-white/85 transition hover:text-white"
                            >
                                <MessageCircle class="size-4 text-emerald-400" />{{ t('Message on WhatsApp') }}
                            </a>
                        </div>

                        <dl v-if="cheapest !== null || site.areas.length" class="mt-12 grid max-w-lg grid-cols-3 gap-6 border-t border-white/10 pt-6">
                            <div v-if="cheapest !== null">
                                <dt class="text-xs text-white/55">{{ t('Packages start from') }}</dt>
                                <dd class="mt-1 text-2xl font-bold tabular-nums">{{ taka(cheapest) }}</dd>
                            </div>
                            <div v-if="fastest !== null">
                                <dt class="text-xs text-white/55">{{ t('Speed up to') }}</dt>
                                <dd class="mt-1 text-2xl font-bold tabular-nums">{{ mbps(fastest) }}<span class="ml-1 text-sm font-medium text-white/55">Mbps</span></dd>
                            </div>
                            <div v-if="site.areas.length">
                                <dt class="text-xs text-white/55">{{ t('Areas we serve') }}</dt>
                                <dd class="mt-1 text-2xl font-bold tabular-nums">{{ n(site.areas.length) }}+</dd>
                            </div>
                        </dl>
                    </div>

                    <!-- decorative speed card: the ISP's own fastest package, featured plan and hours -->
                    <div v-if="fastest !== null" class="relative mx-auto w-full max-w-md lg:mx-0 lg:justify-self-end">
                        <div aria-hidden="true" class="absolute -inset-6 -z-10 rounded-[2.5rem] bg-gradient-to-tr from-primary/40 via-transparent to-primary/20 blur-2xl" />
                        <div class="rounded-3xl border border-white/10 bg-white/[0.06] p-6 shadow-2xl backdrop-blur-xl">
                            <div class="flex items-center justify-between text-sm">
                                <span class="inline-flex items-center gap-2 font-medium text-white/80">
                                    <span class="relative flex size-2.5"
                                        ><span class="absolute inline-flex size-full animate-ping rounded-full bg-emerald-400 opacity-60 motion-reduce:animate-none" /><span
                                            class="relative inline-flex size-2.5 rounded-full bg-emerald-400"
                                    /></span>
                                    {{ t('Speed up to') }}
                                </span>
                                <Wifi class="size-4 text-white/50" />
                            </div>
                            <div class="relative mx-auto mt-4 aspect-[2/1] w-full max-w-xs">
                                <svg viewBox="0 0 200 100" class="size-full" aria-hidden="true">
                                    <path d="M15 95 A85 85 0 0 1 185 95" fill="none" stroke="rgb(255 255 255 / 0.1)" stroke-width="12" stroke-linecap="round" />
                                    <path
                                        d="M15 95 A85 85 0 0 1 185 95"
                                        fill="none"
                                        stroke="hsl(var(--primary))"
                                        stroke-width="12"
                                        stroke-linecap="round"
                                        pathLength="100"
                                        :stroke-dasharray="`${Math.max(4, gauge * 100)} 100`"
                                    />
                                </svg>
                                <div class="absolute inset-x-0 bottom-0 text-center">
                                    <p class="text-5xl font-extrabold tabular-nums leading-none">{{ mbps(fastest) }}</p>
                                    <p class="mt-1 text-xs font-medium uppercase tracking-widest text-white/55">Mbps</p>
                                </div>
                            </div>
                            <div v-if="featured" class="mt-6 flex items-center justify-between gap-3 rounded-2xl bg-white/[0.06] p-4 ring-1 ring-white/10">
                                <div class="min-w-0">
                                    <p class="flex items-center gap-1.5 text-xs text-white/55"><Star class="size-3 text-amber-300" />{{ t('Most popular') }}</p>
                                    <p class="mt-0.5 truncate font-semibold">{{ featured.name }}</p>
                                </div>
                                <p class="shrink-0 text-right">
                                    <span class="text-xl font-bold tabular-nums">{{ taka(featured.price_minor) }}</span>
                                    <span class="block text-xs text-white/55">/ {{ period(featured) }}</span>
                                </p>
                            </div>
                            <div v-if="site.hours" class="mt-3 flex items-center gap-3 rounded-2xl bg-white/[0.06] p-4 text-sm ring-1 ring-white/10">
                                <Clock class="size-4 shrink-0 text-primary" />
                                <span class="text-white/55">{{ t('Office hours') }}</span>
                                <span class="ml-auto truncate font-medium">{{ site.hours }}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- "I want to…": what most visitors came for, one tap away; overlaps the hero edge -->
            <section v-if="intents.length > 1" class="relative z-10 -mt-10 px-4 sm:px-6">
                <div class="mx-auto grid max-w-6xl gap-3 rounded-3xl border bg-card p-3 shadow-xl shadow-black/5 sm:grid-cols-2 lg:grid-cols-4">
                    <a
                        v-for="i in intents"
                        :key="i.label"
                        :href="i.href"
                        :target="opensChat(i.href) ? '_blank' : undefined"
                        rel="noopener"
                        class="group flex items-center gap-3 rounded-2xl p-3 transition hover:bg-muted"
                    >
                        <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary transition group-hover:bg-primary group-hover:text-primary-foreground">
                            <component :is="i.icon" class="size-5" />
                        </span>
                        <span class="flex-1">
                            <span class="block text-xs text-muted-foreground">{{ t('I want to…') }}</span>
                            <span class="block text-sm font-semibold">{{ i.label }}</span>
                        </span>
                        <ArrowRight class="size-4 text-muted-foreground transition group-hover:translate-x-0.5 group-hover:text-primary" />
                    </a>
                </div>
            </section>

            <section v-if="site.packages.length" id="packages" class="scroll-mt-20">
                <div class="mx-auto max-w-6xl px-4 py-20 sm:px-6 sm:py-28">
                    <div class="mx-auto max-w-2xl text-center">
                        <p class="text-sm font-semibold uppercase tracking-widest text-primary">{{ t('Packages') }}</p>
                        <h2 class="mt-3 text-3xl font-bold tracking-tight sm:text-5xl">{{ t('Our packages') }}</h2>
                        <p class="mt-4 text-muted-foreground">{{ t('Choose the speed that fits your home or office.') }}</p>
                        <div v-if="groups.length > 1" class="mt-8 inline-flex rounded-xl border bg-muted/60 p-1" role="tablist">
                            <button
                                v-for="gr in groups"
                                :key="gr"
                                type="button"
                                role="tab"
                                :aria-selected="activeGroup === gr"
                                class="rounded-lg px-5 py-2 text-sm font-semibold transition"
                                :class="activeGroup === gr ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground'"
                                @click="group = gr"
                            >
                                {{ groupLabel(gr) }}
                            </button>
                        </div>
                    </div>

                    <div class="mt-14 grid items-stretch gap-6 sm:grid-cols-2" :class="columns">
                        <article
                            v-for="p in shownPackages"
                            :key="p.id"
                            class="relative flex flex-col rounded-3xl border p-7 transition duration-300 hover:-translate-y-1"
                            :class="
                                p.id === site.featured_package
                                    ? 'border-transparent bg-slate-950 text-white shadow-2xl shadow-primary/25 ring-2 ring-primary lg:scale-[1.03]'
                                    : 'bg-card hover:border-primary/40 hover:shadow-xl'
                            "
                        >
                            <span
                                v-if="p.id === site.featured_package"
                                class="absolute -top-3.5 left-1/2 inline-flex -translate-x-1/2 items-center gap-1 whitespace-nowrap rounded-full bg-primary px-3.5 py-1 text-xs font-semibold text-primary-foreground shadow-lg"
                            >
                                <Star class="size-3" />{{ t('Most popular') }}
                            </span>
                            <h3 class="text-lg font-semibold">{{ p.name }}</h3>
                            <p class="mt-5 flex items-baseline gap-1.5">
                                <span class="text-6xl font-extrabold tabular-nums tracking-tight">{{ mbps(p.speed_down_kbps) }}</span>
                                <span class="text-sm font-semibold" :class="p.id === site.featured_package ? 'text-white/60' : 'text-muted-foreground'">Mbps</span>
                            </p>
                            <p class="mt-5 flex items-baseline gap-1">
                                <span class="text-3xl font-bold tabular-nums">{{ taka(p.price_minor) }}</span>
                                <span class="text-sm" :class="p.id === site.featured_package ? 'text-white/60' : 'text-muted-foreground'">/ {{ period(p) }}</span>
                            </p>
                            <ul class="mt-6 flex-1 space-y-3 border-t pt-6 text-sm" :class="p.id === site.featured_package ? 'border-white/10 text-white/80' : 'text-muted-foreground'">
                                <li class="flex gap-2.5"><Check class="mt-0.5 size-4 shrink-0 text-primary" />{{ fitsFor(p.speed_down_kbps) }}</li>
                                <li class="flex gap-2.5"><Check class="mt-0.5 size-4 shrink-0 text-primary" />{{ t('Upload') }} {{ mbps(p.speed_up_kbps) }} Mbps</li>
                                <li v-if="site.local_links.length" class="flex gap-2.5"><Check class="mt-0.5 size-4 shrink-0 text-primary" />{{ t('BDIX servers included') }}</li>
                            </ul>
                            <a
                                :href="order(p)"
                                :target="external"
                                rel="noopener"
                                class="mt-8 inline-flex h-12 items-center justify-center gap-2 rounded-xl text-sm font-semibold transition"
                                :class="
                                    p.id === site.featured_package
                                        ? 'bg-primary text-primary-foreground shadow-lg shadow-primary/30 hover:brightness-110'
                                        : 'bg-muted text-foreground hover:bg-primary hover:text-primary-foreground'
                                "
                            >
                                {{ t('Get this package') }}<ArrowRight class="size-4" />
                            </a>
                        </article>
                    </div>
                    <p v-if="site.price_note" class="mt-8 text-center text-sm text-muted-foreground">{{ site.price_note }}</p>
                </div>
            </section>

            <section v-if="site.services.length" id="services" class="scroll-mt-20 bg-muted/50">
                <div class="mx-auto max-w-6xl px-4 py-20 sm:px-6 sm:py-28">
                    <div class="max-w-2xl">
                        <p class="text-sm font-semibold uppercase tracking-widest text-primary">{{ t('Services') }}</p>
                        <h2 class="mt-3 text-3xl font-bold tracking-tight sm:text-5xl">{{ t('Our services') }}</h2>
                        <p class="mt-4 text-muted-foreground">{{ t('What you get along with your connection.') }}</p>
                    </div>
                    <ul class="mt-14 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                        <li
                            v-for="(s, i) in site.services"
                            :key="i"
                            class="group rounded-3xl border bg-card p-7 transition duration-300 hover:-translate-y-1 hover:border-primary/40 hover:shadow-xl"
                        >
                            <span
                                class="flex size-12 items-center justify-center rounded-2xl bg-gradient-to-br from-primary to-primary/70 text-primary-foreground shadow-lg shadow-primary/20 transition group-hover:scale-105"
                            >
                                <component :is="serviceIcons[i % serviceIcons.length]" class="size-6" />
                            </span>
                            <h3 class="mt-6 text-lg font-semibold">{{ s.title }}</h3>
                            <p v-if="s.description" class="mt-2 text-sm leading-relaxed text-muted-foreground">{{ s.description }}</p>
                        </li>
                    </ul>
                </div>
            </section>

            <section v-if="site.local_links.length" id="entertainment" class="scroll-mt-20">
                <div class="mx-auto max-w-6xl px-4 py-20 sm:px-6 sm:py-28">
                    <div class="flex flex-wrap items-end justify-between gap-6">
                        <div class="max-w-2xl">
                            <p class="text-sm font-semibold uppercase tracking-widest text-primary">BDIX</p>
                            <h2 class="mt-3 text-3xl font-bold tracking-tight sm:text-5xl">{{ t('Entertainment on our network') }}</h2>
                            <p class="mt-4 text-muted-foreground">
                                {{ t('Live TV, movies and downloads from local (BDIX) servers. They open at full speed from our connection.') }}
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <span v-for="gr in linkGroups" :key="gr.kind" class="inline-flex items-center gap-1.5 rounded-full border bg-card px-3 py-1.5 text-xs font-medium">
                                <component :is="gr.icon" class="size-3.5 text-primary" />{{ gr.label }} · {{ n(gr.links.length) }}
                            </span>
                        </div>
                    </div>
                    <div class="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <template v-for="gr in linkGroups" :key="gr.kind">
                            <a
                                v-for="l in gr.links"
                                :key="l.url"
                                :href="l.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="group flex items-center gap-4 rounded-2xl border bg-card p-4 transition hover:border-primary/40 hover:shadow-lg"
                            >
                                <span class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary transition group-hover:bg-primary group-hover:text-primary-foreground"
                                    ><component :is="gr.icon" class="size-5"
                                /></span>
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate font-semibold">{{ l.title }}</span>
                                    <span class="block truncate text-xs text-muted-foreground">{{ gr.label }} · {{ host(l.url) }}</span>
                                </span>
                                <ExternalLink class="size-4 shrink-0 text-muted-foreground transition group-hover:text-primary" />
                            </a>
                        </template>
                    </div>
                </div>
            </section>

            <section v-if="site.areas.length" id="coverage" class="scroll-mt-20 px-4 sm:px-6">
                <div class="relative mx-auto max-w-6xl overflow-hidden rounded-[2rem] bg-slate-950 text-white">
                    <div aria-hidden="true" class="absolute inset-0">
                        <div class="absolute -right-32 -top-32 size-96 rounded-full bg-primary/35 blur-3xl" />
                        <div class="absolute inset-0 opacity-[0.12] [background-image:radial-gradient(white_1px,transparent_1px)] [background-size:22px_22px]" />
                    </div>
                    <div class="relative grid gap-10 p-8 sm:p-12 lg:grid-cols-[1fr_1.3fr] lg:p-16">
                        <div>
                            <p class="text-sm font-semibold uppercase tracking-widest text-primary">{{ t('Coverage') }}</p>
                            <h2 class="mt-3 text-3xl font-bold tracking-tight sm:text-4xl">{{ t('Where our line reaches') }}</h2>
                            <p class="mt-4 text-white/65">{{ t('We give connections in these areas.') }}</p>
                            <label class="relative mt-8 block">
                                <span class="sr-only">{{ t('Is my area covered?') }}</span>
                                <Search class="pointer-events-none absolute left-4 top-1/2 z-10 size-4 -translate-y-1/2 text-white/50" />
                                <input
                                    v-model="areaQuery"
                                    type="search"
                                    :placeholder="t('Is my area covered?')"
                                    class="h-12 w-full rounded-xl border border-white/15 bg-white/10 pl-11 pr-4 text-sm text-white placeholder:text-white/45 outline-none backdrop-blur transition focus:border-primary focus:bg-white/15"
                                />
                            </label>
                            <a
                                v-if="canReach"
                                :href="ask(t('Is your line available in my area? My area:'))"
                                :target="external"
                                rel="noopener"
                                class="mt-5 inline-flex items-center gap-2 text-sm font-semibold text-white hover:underline"
                            >
                                {{ t('Area not in the list? Ask us') }}<ArrowRight class="size-4" />
                            </a>
                        </div>
                        <div>
                            <ul v-if="areaMatches.length" class="flex flex-wrap content-start gap-2">
                                <li
                                    v-for="a in areaMatches"
                                    :key="a"
                                    class="inline-flex items-center gap-1.5 rounded-full border border-white/10 bg-white/[0.07] px-4 py-2 text-sm font-medium backdrop-blur"
                                >
                                    <MapPin class="size-3.5 text-primary" />{{ a }}
                                </li>
                            </ul>
                            <div v-else class="rounded-2xl border border-dashed border-white/20 p-6 text-sm text-white/70">
                                {{ t('Area not in the list? Ask us') }}
                                <a v-if="canReach" :href="ask(t('Is your line available in my area? My area:') + ' ' + areaQuery)" :target="external" rel="noopener" class="mt-3 inline-flex items-center gap-2 font-semibold text-white hover:underline">
                                    <MessageCircle class="size-4" />{{ areaQuery }}
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section v-if="canReach" class="scroll-mt-20">
                <div class="mx-auto max-w-6xl px-4 py-20 sm:px-6 sm:py-28">
                    <div class="max-w-2xl">
                        <h2 class="text-3xl font-bold tracking-tight sm:text-4xl">{{ t('Already our customer?') }}</h2>
                    </div>
                    <div class="mt-10 grid gap-5 sm:grid-cols-2">
                        <a
                            v-for="c in [
                                { href: ask(t('I want to pay my bill. My customer ID is:')), icon: Receipt, title: t('Pay my bill'), text: t('Tell us your customer ID and we will send the amount and where to pay.') },
                                { href: ask(t('My line has a problem. My customer ID is:')), icon: Wrench, title: t('Report a line problem'), text: t('Tell us your customer ID and what is wrong. Our technician will get in touch.') },
                            ]"
                            :key="c.title"
                            :href="c.href"
                            :target="external"
                            rel="noopener"
                            class="group flex gap-5 rounded-3xl border bg-card p-7 transition duration-300 hover:-translate-y-1 hover:border-primary/40 hover:shadow-xl"
                        >
                            <span class="flex size-14 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary transition group-hover:bg-primary group-hover:text-primary-foreground"
                                ><component :is="c.icon" class="size-6"
                            /></span>
                            <span class="flex-1">
                                <span class="flex items-center justify-between gap-2 text-lg font-semibold"
                                    >{{ c.title }}<ArrowRight class="size-4 text-muted-foreground transition group-hover:translate-x-1 group-hover:text-primary"
                                /></span>
                                <span class="mt-1.5 block text-sm leading-relaxed text-muted-foreground">{{ c.text }}</span>
                            </span>
                        </a>
                    </div>
                </div>
            </section>

            <section v-if="site.faqs.length" id="faq" class="scroll-mt-20 bg-muted/50">
                <div class="mx-auto grid max-w-6xl gap-12 px-4 py-20 sm:px-6 sm:py-28 lg:grid-cols-[1fr_1.6fr]">
                    <div>
                        <p class="text-sm font-semibold uppercase tracking-widest text-primary">{{ t('FAQ') }}</p>
                        <h2 class="mt-3 text-3xl font-bold tracking-tight sm:text-4xl">{{ t('Common questions') }}</h2>
                    </div>
                    <div class="space-y-3">
                        <details
                            v-for="(f, i) in site.faqs"
                            :key="i"
                            class="group rounded-2xl border bg-card px-6 py-5 transition open:shadow-lg open:shadow-black/5"
                            :open="i === 0"
                        >
                            <summary class="flex cursor-pointer list-none items-center justify-between gap-4 font-semibold">
                                {{ f.question }}
                                <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-muted transition group-open:rotate-180 group-open:bg-primary group-open:text-primary-foreground"
                                    ><ChevronDown class="size-4"
                                /></span>
                            </summary>
                            <p class="mt-3 whitespace-pre-line pr-10 text-sm leading-relaxed text-muted-foreground">{{ f.answer }}</p>
                        </details>
                    </div>
                </div>
            </section>

            <section v-if="hasContact" id="contact" class="scroll-mt-20 px-4 py-20 sm:px-6 sm:py-28">
                <div class="relative mx-auto max-w-6xl overflow-hidden rounded-[2rem] bg-primary text-primary-foreground">
                    <div aria-hidden="true" class="absolute inset-0">
                        <div class="absolute -right-24 -top-24 size-96 rounded-full bg-white/15 blur-3xl" />
                        <div class="absolute -bottom-32 -left-16 size-96 rounded-full bg-black/20 blur-3xl" />
                    </div>
                    <div class="relative grid gap-12 p-8 sm:p-12 lg:grid-cols-2 lg:p-16">
                        <div>
                            <h2 class="text-3xl font-bold tracking-tight sm:text-5xl">{{ t('Want a new connection?') }}</h2>
                            <p class="mt-4 max-w-md text-lg opacity-85">{{ t('Call or message us. We will tell you whether our line reaches your address.') }}</p>
                            <div class="mt-9 flex flex-col gap-3 sm:flex-row">
                                <a
                                    v-if="site.phone"
                                    :href="tel"
                                    class="inline-flex h-12 items-center justify-center gap-2 rounded-xl bg-white px-6 text-sm font-semibold text-slate-950 shadow-lg transition hover:bg-white/90"
                                >
                                    <Phone class="size-4" /><span class="tabular-nums">{{ site.phone }}</span>
                                </a>
                                <a
                                    v-if="site.whatsapp"
                                    :href="whatsapp"
                                    target="_blank"
                                    rel="noopener"
                                    class="inline-flex h-12 items-center justify-center gap-2 rounded-xl border border-white/30 bg-white/10 px-6 text-sm font-semibold backdrop-blur transition hover:bg-white/20"
                                >
                                    <MessageCircle class="size-4" />WhatsApp
                                </a>
                            </div>
                        </div>
                        <ul class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-1 lg:justify-self-end">
                            <li v-if="site.address" class="flex gap-4 rounded-2xl bg-white/10 p-4 backdrop-blur">
                                <MapPin class="mt-0.5 size-5 shrink-0 opacity-70" />
                                <div>
                                    <p class="text-xs opacity-70">{{ t('Address') }}</p>
                                    <p class="mt-0.5 whitespace-pre-line font-medium">{{ site.address }}</p>
                                </div>
                            </li>
                            <li v-if="site.hours" class="flex gap-4 rounded-2xl bg-white/10 p-4 backdrop-blur">
                                <Clock class="mt-0.5 size-5 shrink-0 opacity-70" />
                                <div>
                                    <p class="text-xs opacity-70">{{ t('Office hours') }}</p>
                                    <p class="mt-0.5 font-medium">{{ site.hours }}</p>
                                </div>
                            </li>
                            <li v-if="site.email" class="flex gap-4 rounded-2xl bg-white/10 p-4 backdrop-blur">
                                <Mail class="mt-0.5 size-5 shrink-0 opacity-70" />
                                <div class="min-w-0">
                                    <p class="text-xs opacity-70">{{ t('Email') }}</p>
                                    <a :href="`mailto:${site.email}`" class="mt-0.5 block break-all font-medium hover:underline">{{ site.email }}</a>
                                </div>
                            </li>
                        </ul>
                    </div>
                </div>
            </section>
        </main>

        <footer class="border-t bg-card">
            <div class="mx-auto grid max-w-6xl gap-10 px-4 py-14 sm:px-6 md:grid-cols-[1.5fr_1fr_1fr]">
                <div>
                    <div class="flex items-center gap-2.5">
                        <img v-if="logo" :src="logo" alt="" class="h-8 max-w-28 object-contain" />
                        <span v-else class="flex size-8 items-center justify-center rounded-lg bg-primary text-sm font-bold text-primary-foreground">{{ name.charAt(0) }}</span>
                        <span class="font-semibold">{{ name }}</span>
                    </div>
                    <p v-if="site.slogan" class="mt-4 max-w-sm text-sm text-muted-foreground">{{ site.slogan }}</p>
                    <div class="mt-5 flex gap-2">
                        <a v-if="site.facebook" :href="site.facebook" target="_blank" rel="noopener" aria-label="Facebook" class="flex size-9 items-center justify-center rounded-lg border transition hover:border-primary hover:text-primary"
                            ><Facebook class="size-4"
                        /></a>
                        <a v-if="site.whatsapp" :href="whatsapp" target="_blank" rel="noopener" aria-label="WhatsApp" class="flex size-9 items-center justify-center rounded-lg border transition hover:border-primary hover:text-primary"
                            ><MessageCircle class="size-4"
                        /></a>
                        <a v-if="site.email" :href="`mailto:${site.email}`" :aria-label="t('Email')" class="flex size-9 items-center justify-center rounded-lg border transition hover:border-primary hover:text-primary"
                            ><Mail class="size-4"
                        /></a>
                    </div>
                </div>
                <nav v-if="sections.length" class="text-sm">
                    <p class="font-semibold">{{ name }}</p>
                    <ul class="mt-4 space-y-2.5 text-muted-foreground">
                        <li v-for="s in sections" :key="s.id"><a :href="`#${s.id}`" class="transition hover:text-foreground">{{ s.label }}</a></li>
                    </ul>
                </nav>
                <div class="text-sm">
                    <p class="font-semibold">{{ t('Contact') }}</p>
                    <ul class="mt-4 space-y-2.5 text-muted-foreground">
                        <li v-if="site.phone"><a :href="tel" class="inline-flex items-center gap-2 tabular-nums hover:text-foreground"><Phone class="size-4" />{{ site.phone }}</a></li>
                        <li v-if="site.hours" class="flex items-center gap-2"><Clock class="size-4" />{{ site.hours }}</li>
                        <li>
                            <Link :href="signedIn ? route('dashboard') : route('login')" class="inline-flex items-center gap-2 hover:text-foreground"
                                ><component :is="signedIn ? LayoutDashboard : LogIn" class="size-4" />{{ signedIn ? t('Dashboard') : t('Staff sign in') }}</Link
                            >
                        </li>
                    </ul>
                </div>
            </div>
            <div class="border-t">
                <p class="mx-auto max-w-6xl px-4 py-5 text-xs text-muted-foreground sm:px-6">© {{ n(year) }} {{ name }}</p>
            </div>
        </footer>

        <!-- on a phone the two ways to reach the ISP stay under the thumb -->
        <div
            v-if="canReach"
            class="fixed inset-x-0 bottom-0 z-30 grid gap-2 border-t bg-background/90 p-2 backdrop-blur-xl md:hidden"
            :class="site.phone && site.whatsapp ? 'grid-cols-2' : 'grid-cols-1'"
        >
            <a v-if="site.phone" :href="tel" class="inline-flex h-12 items-center justify-center gap-2 rounded-xl bg-primary text-sm font-semibold text-primary-foreground"
                ><Phone class="size-4" />{{ t('Call') }}</a
            >
            <a
                v-if="site.whatsapp"
                :href="whatsapp"
                target="_blank"
                rel="noopener"
                class="inline-flex h-12 items-center justify-center gap-2 rounded-xl bg-emerald-600 text-sm font-semibold text-white"
                ><MessageCircle class="size-4" />WhatsApp</a
            >
        </div>
    </div>
</template>
