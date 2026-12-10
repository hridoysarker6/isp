<script setup lang="ts">
import LanguageSwitch from '@/components/LanguageSwitch.vue';
import { useBranding } from '@/composables/useBranding';
import { useI18n } from '@/lib/i18n';
import type { SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    ArrowRight,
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
import { computed, ref, type Component } from 'vue';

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
</script>

<template>
    <Head :title="name" />
    <div class="min-h-svh bg-background pb-16 text-foreground md:pb-0">
        <header class="sticky top-0 z-30 border-b bg-background/85 backdrop-blur">
            <div class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-3 px-4 sm:px-6">
                <a href="#top" class="flex min-w-0 items-center gap-3">
                    <img v-if="logo" :src="logo" alt="" class="h-9 max-w-32 shrink-0 object-contain" />
                    <span
                        v-else
                        class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-primary font-semibold text-primary-foreground"
                        >{{ name.charAt(0) }}</span
                    >
                    <span class="truncate font-semibold" :class="logo ? 'hidden sm:inline' : ''">{{ name }}</span>
                </a>
                <nav class="hidden items-center gap-6 text-sm text-muted-foreground lg:flex">
                    <a v-for="s in sections" :key="s.id" :href="`#${s.id}`" class="transition-colors hover:text-foreground">{{ s.label }}</a>
                </nav>
                <div class="flex shrink-0 items-center gap-2">
                    <LanguageSwitch />
                    <a
                        v-if="site.phone"
                        :href="tel"
                        class="hidden h-9 items-center gap-2 rounded-full bg-primary px-4 text-sm font-semibold text-primary-foreground transition hover:opacity-90 sm:inline-flex"
                    >
                        <Phone class="size-4" />{{ t('Call') }}
                    </a>
                    <Link
                        :href="signedIn ? route('dashboard') : route('login')"
                        :aria-label="signedIn ? t('Dashboard') : t('Staff sign in')"
                        class="hidden h-9 items-center gap-2 rounded-full border px-3 text-sm font-medium transition-colors hover:bg-muted md:inline-flex"
                    >
                        <component :is="signedIn ? LayoutDashboard : LogIn" class="size-4" />
                        <span class="hidden xl:inline">{{ signedIn ? t('Dashboard') : t('Staff sign in') }}</span>
                    </Link>
                    <button
                        type="button"
                        class="inline-flex size-9 items-center justify-center rounded-full border lg:hidden"
                        :aria-label="t('Menu')"
                        :aria-expanded="menuOpen"
                        @click="menuOpen = !menuOpen"
                    >
                        <component :is="menuOpen ? X : Menu" class="size-4" />
                    </button>
                </div>
            </div>
            <nav v-if="menuOpen" class="border-t bg-background px-4 py-2 lg:hidden">
                <a
                    v-for="s in sections"
                    :key="s.id"
                    :href="`#${s.id}`"
                    class="block rounded-lg px-3 py-3 text-sm font-medium hover:bg-muted"
                    @click="menuOpen = false"
                    >{{ s.label }}</a
                >
                <Link
                    :href="signedIn ? route('dashboard') : route('login')"
                    class="block rounded-lg px-3 py-3 text-sm text-muted-foreground hover:bg-muted"
                    >{{ signedIn ? t('Dashboard') : t('Staff sign in') }}</Link
                >
            </nav>
        </header>

        <main id="top">
            <!-- hero: one big promise, the hotline in plain sight, and a short "I want to…" menu -->
            <section class="relative isolate overflow-hidden">
                <div
                    aria-hidden="true"
                    class="absolute inset-0 -z-10 bg-[radial-gradient(50rem_28rem_at_90%_-10%,hsl(var(--primary)/0.16),transparent_70%),radial-gradient(36rem_22rem_at_-10%_100%,hsl(var(--primary)/0.10),transparent_70%)]"
                />
                <div class="mx-auto grid max-w-6xl items-center gap-10 px-4 pb-14 pt-12 sm:px-6 sm:pb-20 sm:pt-20 lg:grid-cols-[1.4fr_1fr]">
                    <div>
                        <p class="flex items-center gap-3 text-sm font-medium text-primary"><span class="h-px w-8 bg-primary" />{{ name }}</p>
                        <h1 class="mt-5 text-balance text-4xl font-extrabold leading-[1.25] tracking-tight sm:text-6xl sm:leading-[1.15]">
                            {{ site.slogan || name }}
                        </h1>
                        <p v-if="site.about" class="mt-5 max-w-xl whitespace-pre-line text-base leading-relaxed text-muted-foreground sm:text-lg">
                            {{ site.about }}
                        </p>

                        <div class="mt-8 flex flex-col gap-3 sm:flex-row sm:items-center">
                            <a
                                v-if="site.phone"
                                :href="tel"
                                class="inline-flex items-center gap-3 rounded-full bg-primary py-2.5 pl-2.5 pr-6 text-primary-foreground shadow-lg shadow-primary/25 transition hover:opacity-95"
                            >
                                <span class="flex size-10 items-center justify-center rounded-full bg-white/20"><Phone class="size-5" /></span>
                                <span class="leading-tight">
                                    <span class="block text-xs opacity-80">{{ t('Call us now') }}</span>
                                    <span class="block text-lg font-bold tabular-nums">{{ site.phone }}</span>
                                </span>
                            </a>
                            <a
                                v-if="site.whatsapp"
                                :href="whatsapp"
                                target="_blank"
                                rel="noopener"
                                class="inline-flex h-12 items-center justify-center gap-2 rounded-full border bg-card px-6 text-sm font-semibold transition-colors hover:bg-muted"
                            >
                                <MessageCircle class="size-4 text-emerald-600" />{{ t('Message on WhatsApp') }}
                            </a>
                            <a
                                v-else-if="!site.phone && site.packages.length"
                                href="#packages"
                                class="inline-flex h-12 items-center justify-center gap-2 rounded-full bg-primary px-6 text-sm font-semibold text-primary-foreground"
                            >
                                {{ t('See packages') }}<ArrowRight class="size-4" />
                            </a>
                        </div>

                        <div v-if="intents.length > 1" class="mt-10">
                            <p class="text-sm font-medium text-muted-foreground">{{ t('I want to…') }}</p>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <a
                                    v-for="i in intents"
                                    :key="i.label"
                                    :href="i.href"
                                    :target="opensChat(i.href) ? '_blank' : undefined"
                                    rel="noopener"
                                    class="inline-flex items-center gap-2 rounded-full border bg-card px-4 py-2 text-sm font-medium shadow-sm transition hover:border-primary hover:text-primary"
                                >
                                    <component :is="i.icon" class="size-4" />{{ i.label }}
                                </a>
                            </div>
                        </div>
                    </div>

                    <dl v-if="cheapest !== null || site.hours || site.areas.length" class="grid grid-cols-2 gap-3">
                        <div v-if="cheapest !== null" class="rounded-2xl border bg-card p-5 shadow-sm">
                            <dt class="text-sm text-muted-foreground">{{ t('Packages start from') }}</dt>
                            <dd class="mt-2 text-3xl font-bold tabular-nums">{{ taka(cheapest) }}</dd>
                        </div>
                        <div v-if="fastest !== null" class="rounded-2xl border bg-card p-5 shadow-sm">
                            <dt class="text-sm text-muted-foreground">{{ t('Speed up to') }}</dt>
                            <dd class="mt-2 text-3xl font-bold tabular-nums">
                                {{ mbps(fastest) }} <span class="text-base font-medium text-muted-foreground">Mbps</span>
                            </dd>
                        </div>
                        <div v-if="site.areas.length" class="rounded-2xl border bg-card p-5 shadow-sm">
                            <dt class="text-sm text-muted-foreground">{{ t('Areas we serve') }}</dt>
                            <dd class="mt-2 text-3xl font-bold tabular-nums">{{ n(site.areas.length) }}</dd>
                        </div>
                        <div v-if="site.local_links.length" class="rounded-2xl border bg-card p-5 shadow-sm">
                            <dt class="text-sm text-muted-foreground">{{ t('BDIX servers') }}</dt>
                            <dd class="mt-2 text-3xl font-bold tabular-nums">{{ n(site.local_links.length) }}</dd>
                        </div>
                        <div v-if="site.hours" class="col-span-2 flex items-center gap-3 rounded-2xl bg-primary/10 p-5">
                            <Clock class="size-5 shrink-0 text-primary" />
                            <div>
                                <dt class="text-sm text-muted-foreground">{{ t('Office hours') }}</dt>
                                <dd class="font-semibold">{{ site.hours }}</dd>
                            </div>
                        </div>
                    </dl>
                </div>
            </section>

            <section v-if="site.packages.length" id="packages" class="scroll-mt-16 border-t bg-muted/40">
                <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6 sm:py-20">
                    <div class="flex flex-wrap items-end justify-between gap-4">
                        <div>
                            <h2 class="text-2xl font-bold sm:text-4xl">{{ t('Our packages') }}</h2>
                            <p class="mt-2 text-muted-foreground">{{ t('Choose the speed that fits your home or office.') }}</p>
                        </div>
                        <div v-if="groups.length > 1" class="inline-flex rounded-full border bg-card p-1" role="tablist">
                            <button
                                v-for="g in groups"
                                :key="g"
                                type="button"
                                role="tab"
                                :aria-selected="activeGroup === g"
                                class="rounded-full px-4 py-1.5 text-sm font-medium transition"
                                :class="activeGroup === g ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground'"
                                @click="group = g"
                            >
                                {{ groupLabel(g) }}
                            </button>
                        </div>
                    </div>

                    <div class="mt-10 grid gap-5 sm:grid-cols-2" :class="columns">
                        <article
                            v-for="p in shownPackages"
                            :key="p.id"
                            class="relative flex flex-col rounded-3xl border bg-card p-6 transition hover:-translate-y-0.5 hover:shadow-xl"
                            :class="
                                p.id === site.featured_package
                                    ? 'border-primary shadow-lg shadow-primary/10 ring-2 ring-primary/30'
                                    : 'hover:border-primary/50'
                            "
                        >
                            <span
                                v-if="p.id === site.featured_package"
                                class="absolute -top-3 left-6 inline-flex items-center gap-1 rounded-full bg-primary px-3 py-1 text-xs font-semibold text-primary-foreground"
                            >
                                <Star class="size-3" />{{ t('Most popular') }}
                            </span>
                            <h3 class="font-semibold">{{ p.name }}</h3>
                            <p class="mt-4 flex items-baseline gap-1.5">
                                <span class="text-5xl font-extrabold tabular-nums">{{ mbps(p.speed_down_kbps) }}</span>
                                <span class="text-sm font-medium text-muted-foreground">Mbps</span>
                            </p>
                            <ul class="mt-4 space-y-2 text-sm text-muted-foreground">
                                <li class="flex gap-2"><Check class="mt-0.5 size-4 shrink-0 text-primary" />{{ fitsFor(p.speed_down_kbps) }}</li>
                                <li class="flex gap-2">
                                    <Check class="mt-0.5 size-4 shrink-0 text-primary" />{{ t('Upload') }} {{ mbps(p.speed_up_kbps) }} Mbps
                                </li>
                                <li v-if="site.local_links.length" class="flex gap-2">
                                    <Check class="mt-0.5 size-4 shrink-0 text-primary" />{{ t('BDIX servers included') }}
                                </li>
                            </ul>
                            <p class="mt-6 flex items-baseline gap-1 border-t pt-5">
                                <span class="text-3xl font-bold tabular-nums">{{ taka(p.price_minor) }}</span>
                                <span class="text-sm text-muted-foreground">/ {{ period(p) }}</span>
                            </p>
                            <a
                                :href="order(p)"
                                :target="external"
                                rel="noopener"
                                class="mt-5 inline-flex h-11 items-center justify-center gap-2 rounded-full text-sm font-semibold transition"
                                :class="
                                    p.id === site.featured_package
                                        ? 'bg-primary text-primary-foreground hover:opacity-90'
                                        : 'border border-primary/40 text-primary hover:bg-primary hover:text-primary-foreground'
                                "
                            >
                                {{ t('Get this package') }}<ArrowRight class="size-4" />
                            </a>
                        </article>
                    </div>
                    <p v-if="site.price_note" class="mt-6 text-sm text-muted-foreground">{{ site.price_note }}</p>
                </div>
            </section>

            <section v-if="site.local_links.length" id="entertainment" class="scroll-mt-16 border-t">
                <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6 sm:py-20">
                    <h2 class="text-2xl font-bold sm:text-4xl">{{ t('Entertainment on our network') }}</h2>
                    <p class="mt-2 max-w-2xl text-muted-foreground">
                        {{ t('Live TV, movies and downloads from local (BDIX) servers. They open at full speed from our connection.') }}
                    </p>
                    <div class="mt-10 space-y-8">
                        <div v-for="g in linkGroups" :key="g.kind">
                            <h3 class="flex items-center gap-2 text-sm font-semibold text-muted-foreground">
                                <component :is="g.icon" class="size-4" />{{ g.label }}
                            </h3>
                            <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <a
                                    v-for="l in g.links"
                                    :key="l.url"
                                    :href="l.url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="group flex items-center gap-3 rounded-2xl border bg-card p-4 transition hover:border-primary hover:shadow-md"
                                >
                                    <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary"
                                        ><component :is="g.icon" class="size-5"
                                    /></span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate font-semibold">{{ l.title }}</span>
                                        <span class="block truncate text-xs text-muted-foreground">{{ host(l.url) }}</span>
                                    </span>
                                    <ExternalLink class="size-4 shrink-0 text-muted-foreground transition group-hover:text-primary" />
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section v-if="site.areas.length" id="coverage" class="scroll-mt-16 border-t bg-muted/40">
                <div class="mx-auto grid max-w-6xl gap-10 px-4 py-16 sm:px-6 sm:py-20 lg:grid-cols-[1fr_2fr]">
                    <div>
                        <h2 class="text-2xl font-bold sm:text-4xl">{{ t('Where our line reaches') }}</h2>
                        <p class="mt-2 text-muted-foreground">{{ t('We give connections in these areas.') }}</p>
                        <a
                            v-if="canReach"
                            :href="ask(t('Is your line available in my area? My area:'))"
                            :target="external"
                            rel="noopener"
                            class="mt-6 inline-flex items-center gap-2 text-sm font-semibold text-primary hover:underline"
                        >
                            {{ t('Area not in the list? Ask us') }}<ArrowRight class="size-4" />
                        </a>
                    </div>
                    <ul class="flex flex-wrap content-start gap-2">
                        <li
                            v-for="a in site.areas"
                            :key="a"
                            class="inline-flex items-center gap-1.5 rounded-full border bg-card px-4 py-2 text-sm font-medium"
                        >
                            <MapPin class="size-3.5 text-primary" />{{ a }}
                        </li>
                    </ul>
                </div>
            </section>

            <section v-if="site.services.length" id="services" class="scroll-mt-16 border-t">
                <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6 sm:py-20">
                    <h2 class="text-2xl font-bold sm:text-4xl">{{ t('Our services') }}</h2>
                    <p class="mt-2 text-muted-foreground">{{ t('What you get along with your connection.') }}</p>
                    <ul class="mt-10 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <li v-for="(s, i) in site.services" :key="i" class="rounded-3xl border bg-card p-6">
                            <span
                                class="flex size-10 items-center justify-center rounded-xl bg-primary/10 text-sm font-bold tabular-nums text-primary"
                                >{{ n(i + 1) }}</span
                            >
                            <h3 class="mt-4 font-semibold">{{ s.title }}</h3>
                            <p v-if="s.description" class="mt-1.5 text-sm leading-relaxed text-muted-foreground">{{ s.description }}</p>
                        </li>
                    </ul>
                </div>
            </section>

            <section v-if="canReach" class="border-t bg-muted/40">
                <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6">
                    <h2 class="text-2xl font-bold sm:text-3xl">{{ t('Already our customer?') }}</h2>
                    <div class="mt-8 grid gap-4 sm:grid-cols-2">
                        <a
                            :href="ask(t('I want to pay my bill. My customer ID is:'))"
                            :target="external"
                            rel="noopener"
                            class="group flex gap-4 rounded-3xl border bg-card p-6 transition hover:border-primary hover:shadow-md"
                        >
                            <span class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
                                ><Receipt class="size-6"
                            /></span>
                            <span>
                                <span class="block font-semibold">{{ t('Pay my bill') }}</span>
                                <span class="mt-1 block text-sm text-muted-foreground">{{
                                    t('Tell us your customer ID and we will send the amount and where to pay.')
                                }}</span>
                            </span>
                        </a>
                        <a
                            :href="ask(t('My line has a problem. My customer ID is:'))"
                            :target="external"
                            rel="noopener"
                            class="group flex gap-4 rounded-3xl border bg-card p-6 transition hover:border-primary hover:shadow-md"
                        >
                            <span class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
                                ><Wrench class="size-6"
                            /></span>
                            <span>
                                <span class="block font-semibold">{{ t('Report a line problem') }}</span>
                                <span class="mt-1 block text-sm text-muted-foreground">{{
                                    t('Tell us your customer ID and what is wrong. Our technician will get in touch.')
                                }}</span>
                            </span>
                        </a>
                    </div>
                </div>
            </section>

            <section v-if="site.faqs.length" id="faq" class="scroll-mt-16 border-t">
                <div class="mx-auto grid max-w-6xl gap-10 px-4 py-16 sm:px-6 sm:py-20 lg:grid-cols-[1fr_2fr]">
                    <h2 class="text-2xl font-bold sm:text-4xl">{{ t('Common questions') }}</h2>
                    <div class="divide-y rounded-3xl border bg-card">
                        <details v-for="(f, i) in site.faqs" :key="i" class="group px-6 py-5" :open="i === 0">
                            <summary class="flex cursor-pointer list-none items-center justify-between gap-4 font-semibold">
                                {{ f.question }}<ChevronDown class="size-5 shrink-0 text-muted-foreground transition group-open:rotate-180" />
                            </summary>
                            <p class="mt-3 whitespace-pre-line text-sm leading-relaxed text-muted-foreground">{{ f.answer }}</p>
                        </details>
                    </div>
                </div>
            </section>

            <section v-if="hasContact" id="contact" class="scroll-mt-16 bg-primary text-primary-foreground">
                <div class="mx-auto grid max-w-6xl gap-12 px-4 py-16 sm:px-6 sm:py-20 lg:grid-cols-2">
                    <div>
                        <h2 class="text-3xl font-bold sm:text-4xl">{{ t('Want a new connection?') }}</h2>
                        <p class="mt-3 max-w-md opacity-80">{{ t('Call or message us. We will tell you whether our line reaches your address.') }}</p>
                        <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                            <a
                                v-if="site.phone"
                                :href="tel"
                                class="inline-flex h-12 items-center justify-center gap-2 rounded-full bg-white px-6 text-sm font-semibold text-slate-950 transition-colors hover:bg-white/90"
                            >
                                <Phone class="size-4" />{{ site.phone }}
                            </a>
                            <a
                                v-if="site.whatsapp"
                                :href="whatsapp"
                                target="_blank"
                                rel="noopener"
                                class="inline-flex h-12 items-center justify-center gap-2 rounded-full border border-white/40 px-6 text-sm font-semibold transition-colors hover:bg-white/10"
                            >
                                <MessageCircle class="size-4" />WhatsApp
                            </a>
                        </div>
                    </div>
                    <ul class="space-y-5 text-sm lg:justify-self-end">
                        <li v-if="site.address" class="flex gap-4">
                            <MapPin class="mt-0.5 size-5 shrink-0 opacity-60" />
                            <div>
                                <p class="opacity-60">{{ t('Address') }}</p>
                                <p class="mt-0.5 whitespace-pre-line">{{ site.address }}</p>
                            </div>
                        </li>
                        <li v-if="site.hours" class="flex gap-4">
                            <Clock class="mt-0.5 size-5 shrink-0 opacity-60" />
                            <div>
                                <p class="opacity-60">{{ t('Office hours') }}</p>
                                <p class="mt-0.5">{{ site.hours }}</p>
                            </div>
                        </li>
                        <li v-if="site.email" class="flex gap-4">
                            <Mail class="mt-0.5 size-5 shrink-0 opacity-60" />
                            <div class="min-w-0">
                                <p class="opacity-60">{{ t('Email') }}</p>
                                <a :href="`mailto:${site.email}`" class="mt-0.5 block break-all hover:underline">{{ site.email }}</a>
                            </div>
                        </li>
                        <li v-if="site.facebook" class="flex gap-4">
                            <Facebook class="mt-0.5 size-5 shrink-0 opacity-60" />
                            <div class="min-w-0">
                                <p class="opacity-60">Facebook</p>
                                <a :href="site.facebook" target="_blank" rel="noopener" class="mt-0.5 block break-all hover:underline">{{
                                    site.facebook
                                }}</a>
                            </div>
                        </li>
                    </ul>
                </div>
            </section>
        </main>

        <footer class="border-t bg-background text-muted-foreground">
            <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-2 px-4 py-6 text-sm sm:px-6">
                <p>© {{ n(year) }} {{ name }}</p>
                <Link :href="signedIn ? route('dashboard') : route('login')" class="hover:text-foreground">{{
                    signedIn ? t('Dashboard') : t('Staff sign in')
                }}</Link>
            </div>
        </footer>

        <!-- on a phone the two ways to reach the ISP stay under the thumb -->
        <div
            v-if="canReach"
            class="fixed inset-x-0 bottom-0 z-30 grid gap-2 border-t bg-background/95 p-2 backdrop-blur md:hidden"
            :class="site.phone && site.whatsapp ? 'grid-cols-2' : 'grid-cols-1'"
        >
            <a
                v-if="site.phone"
                :href="tel"
                class="inline-flex h-12 items-center justify-center gap-2 rounded-full bg-primary text-sm font-semibold text-primary-foreground"
                ><Phone class="size-4" />{{ t('Call') }}</a
            >
            <a
                v-if="site.whatsapp"
                :href="whatsapp"
                target="_blank"
                rel="noopener"
                class="inline-flex h-12 items-center justify-center gap-2 rounded-full bg-emerald-600 text-sm font-semibold text-white"
                ><MessageCircle class="size-4" />WhatsApp</a
            >
        </div>
    </div>
</template>
