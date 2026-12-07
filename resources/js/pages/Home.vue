<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    ArrowRight,
    Banknote,
    BellRing,
    Check,
    CheckCircle2,
    Database,
    Gauge,
    HandCoins,
    History,
    KeyRound,
    LockKeyhole,
    Menu,
    MessageSquareText,
    Network,
    Plus,
    ScrollText,
    ShieldCheck,
    Timer,
    UsersRound,
    Wifi,
    X,
} from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, type Directive } from 'vue';

const props = defineProps<{ baseDomain: string; trialDays: number }>();
const appName = usePage().props.name as string;
const trial = props.trialDays.toLocaleString('bn-BD'); // ১৪, not 14

// "Where do I sign in?": each ISP has its own address, so ask for the subdomain and go there.
const slug = ref('');
const go = () => {
    const s = slug.value.trim().toLowerCase();
    if (s === '') return;
    const port = window.location.port ? `:${window.location.port}` : '';
    window.location.href = `${window.location.protocol}//${s}.${props.baseDomain}${port}/login`;
};

const nav = [
    { href: '#guards', label: 'নিরাপদ সাসপেন্ড' },
    { href: '#features', label: 'ফিচার' },
    { href: '#how', label: 'শুরু করবেন যেভাবে' },
    { href: '#faq', label: 'প্রশ্নোত্তর' },
];
const menu = ref(false);
const scrolled = ref(false);
const onScroll = () => (scrolled.value = window.scrollY > 16);

// The little story in the hero: a late line is limited, the money arrives by SMS, the line comes back by itself.
const story = [
    { status: 'সীমিত', note: 'বিল বকেয়া · ৳৮০০', event: 'সতর্কতা SMS পাঠানো হয়েছিল' },
    { status: 'সীমিত', note: 'পেমেন্ট SMS এসেছে', event: 'bKash ৳৮০০ পাওয়া গেছে' },
    { status: 'সীমিত', note: 'সঠিক বিল খুঁজে বসানো হলো', event: 'বিলে মিলেছে, জার্নালে এন্ট্রি' },
    { status: 'চালু', note: 'বকেয়া নেই', event: 'লাইন নিজে থেকে চালু হলো' },
];
const step = ref(0);
const now = computed(() => story[step.value]);
let timer: number | undefined;

const bars = [38, 52, 47, 60, 55, 72, 66, 80, 74, 88, 83, 96];

const ticker = ['MikroTik ও PPPoE', 'bKash / Nagad SMS ম্যাচিং', 'ডাবল-এন্ট্রি হিসাব', 'নিরাপদ অটো-সাসপেন্ড', 'প্রতি-ISP আলাদা ডাটাবেস', 'সম্পূর্ণ অডিট লগ', '"বিল দিন" পেজ', 'রোল ও অনুমোদন'];

const guards = [
    { icon: Gauge, title: 'ব্লাস্ট-রেডিয়াস সীমা', text: 'একদিনে স্বাভাবিকের চেয়ে অনেক বেশি লাইন কাটতে গেলে রান নিজে থেমে যায়। আপনি প্রিভিউ দেখে অনুমোদন দেন।' },
    { icon: Banknote, title: 'পেমেন্ট ফিড ঠিক না থাকলে কাটে না', text: 'SMS-ফরওয়ার্ডার অফলাইন বা চেইন ভাঙা থাকলে সাসপেন্ড বন্ধ। না পাওয়া পেমেন্টের জন্য গ্রাহক শাস্তি পায় না।' },
    { icon: HandCoins, title: 'প্রমিজ-টু-পে ও অব্যাহতি', text: 'কথা দেওয়া তারিখ পর্যন্ত লাইন চালু। VIP বা চলমান আলোচনার গ্রাহককে নির্দিষ্ট মেয়াদে বাদ রাখা যায়।' },
    { icon: BellRing, title: 'আগে সতর্কতা, কাল কারা কাটবে তার তালিকা', text: 'কাটার আগে SMS সতর্কতা যায়। আগের দিনই দেখতে পারেন কাল কাদের লাইন সীমিত হবে।' },
    { icon: Timer, title: 'ধাপে ধাপে: সীমিত → বন্ধ', text: 'প্রথমে সীমিত গতি ও "বিল দিন" পেজ, কয়েক দিন পর বন্ধ। ধাপ ও দিন আপনি ঠিক করেন।' },
    { icon: History, title: 'প্রতিটা সিদ্ধান্তের কারণ লেখা', text: 'কেন লাইন সীমিত, কখন, কে করেছে — সব টাইমলাইনে। পেমেন্ট এলে নিজে থেকে চালু।' },
];

const ladder = [
    { title: 'বিল ইস্যু', text: 'SMS ও "বিল দিন" লিংক', dot: 'bg-teal-500' },
    { title: 'গ্রেস শেষ', text: 'সতর্কতা SMS, আগের দিন তালিকা', dot: 'bg-amber-500' },
    { title: 'সীমিত', text: 'কম গতি, শুধু পেমেন্ট পেজ খোলে', dot: 'bg-orange-500' },
    { title: 'বন্ধ', text: 'নির্দিষ্ট দিন পর; পেমেন্টে সাথে সাথে চালু', dot: 'bg-rose-500' },
];

const features = [
    { icon: Network, title: 'MikroTik ও PPPoE নিয়ন্ত্রণ', text: 'রাউটার যোগ, প্রোফাইল, সেশন, সীমিত/বন্ধ করা — কমান্ড কিউতে, ব্যর্থ হলে আবার চেষ্টা, সিঙ্ক স্ট্যাটাস দেখা যায়।' },
    { icon: Banknote, title: '"বিল দিন" পেজ', text: 'সীমিত গ্রাহক SMS-এর লিংকে নিজের বকেয়া ও পেমেন্ট নম্বর দেখে, "পেমেন্ট করেছি" জানালে টিকেট খোলে।' },
    { icon: UsersRound, title: 'রোল, স্কোপ ও অনুমোদন', text: 'কে কোন এলাকা/POP দেখবে ঠিক করুন। বড় কাজে দ্বিতীয়জনের অনুমোদন (maker-checker) ও পাসওয়ার্ড পুনরায় চাওয়া।' },
    { icon: ShieldCheck, title: 'সম্পূর্ণ অডিট লগ', text: 'কে কী করেছে, কখন, কোন আইপি থেকে — আর কেউ বদলাতে পারে না। সংবেদনশীল তথ্য দেখলে তারও লগ।' },
];

const steps = [
    { n: '১', title: 'আবেদন করুন', text: 'ISP-র নাম, পছন্দের ঠিকানা ও মালিকের তথ্য দিন। ইমেইলে নিশ্চিত করুন।' },
    { n: '২', title: 'আমরা যাচাই করে অনুমোদন দিই', text: 'অনুমোদন হলেই আপনার আলাদা ডাটাবেস ও ঠিকানা তৈরি হয়। ধাপগুলো স্বয়ংক্রিয়।' },
    { n: '৩', title: `${trial} দিনের ট্রায়াল, ঝুঁকি ছাড়া শুরু`, text: 'প্রথমে "শ্যাডো মোড": সফটওয়্যার শুধু দেখে ও হিসাব করে, আপনার রাউটারে হাত দেয় না। ভরসা এলে লাইভ করুন।' },
];

const security = [
    { icon: Database, text: 'প্রতিটা ISP-র আলাদা ডাটাবেস ও আলাদা ইউজার। এক ISP-র ডাটা অন্যজন কোনোভাবে দেখতে পারে না।' },
    { icon: KeyRound, text: 'সংবেদনশীল তথ্য (যেমন রাউটারের পাসওয়ার্ড) প্রতি-ISP চাবিতে এনক্রিপ্ট করা।' },
    { icon: LockKeyhole, text: 'সাপোর্ট টিমের আপনার অ্যাকাউন্টে ঢোকা সীমিত সময়ের, কারণসহ লগ করা।' },
];

// Only what is not finished yet (docs/17). Take an item off once it works with the real service or device.
const soon = [
    'bKash ও SSLCommerz অনলাইন পেমেন্ট (আসল অ্যাকাউন্টে যাচাই বাকি)',
    'Nagad অনলাইন পেমেন্ট',
    'SMS গেটওয়ে সংযোগ',
    'SMS ফরওয়ার্ডার Android অ্যাপ',
    'গ্রাহক পোর্টাল ও মোবাইল অ্যাপ',
    'কালেক্টরের অফলাইন মোড',
    'টেকনিশিয়ান অ্যাপ',
    'টিকেট SLA ও ফাইল সংযুক্তি',
    'ইনভেন্টরি ও সরল অ্যাকাউন্টিং',
    'OLT/ONU ও হটস্পট',
];

const faqs = [
    { q: 'আমার পুরোনো সফটওয়্যারের ডাটা কি আনা যাবে?', a: 'গ্রাহকের তালিকা এক্সেল/CSV থেকে ইমপোর্ট করা যায়, ভুল সারি আলাদা দেখায়। শ্যাডো মোডে পুরোনো সিস্টেম চালু রেখেই পাশাপাশি মিলিয়ে দেখা যায়।' },
    { q: 'ভুল করে গ্রাহকের লাইন কেটে গেলে?', a: 'সেজন্যই এতগুলো গার্ড। তবু কাটা হলে পেমেন্ট বা অনুমোদনের সাথে সাথে লাইন নিজে চালু হয়, আর টাইমলাইনে কারণ দেখা যায়।' },
    { q: 'আমার ডাটা কি নিরাপদ?', a: 'প্রতিটা ISP-র ডাটাবেস আলাদা, সংবেদনশীল তথ্য এনক্রিপ্টেড, সব কাজের অডিট লগ আছে। নিয়মিত ব্যাকআপ ও রিস্টোর কমান্ড আছে।' },
    { q: 'মূল্য কত?', a: 'প্ল্যান ও মূল্য এখনো চূড়ান্ত হয়নি। ট্রায়ালে সব ব্যবহার করে দেখতে পারবেন, কোনো কার্ড লাগবে না।' },
    { q: 'কোন ফিচারগুলো এখনো আসেনি?', a: 'ওপরের "শীঘ্রই আসছে" তালিকা দেখুন। যা তালিকায় নেই তা এখনই চালু।' },
];
const open = ref<number | null>(0);

// Blocks fade up as they scroll into view. Without motion (or without the observer) they are simply there.
const calm = () => typeof window === 'undefined' || window.matchMedia('(prefers-reduced-motion: reduce)').matches || !('IntersectionObserver' in window);
const observers = new WeakMap<Element, IntersectionObserver>();
const vReveal: Directive<HTMLElement, number | undefined> = {
    mounted(el, { value }) {
        if (calm() || el.getBoundingClientRect().top < window.innerHeight) return;
        el.classList.add('reveal');
        el.style.transitionDelay = `${value ?? 0}ms`;
        const io = new IntersectionObserver(
            ([entry]) => {
                if (!entry.isIntersecting) return;
                el.classList.add('reveal-in');
                io.disconnect();
            },
            { threshold: 0.12 },
        );
        io.observe(el);
        observers.set(el, io);
    },
    unmounted(el) {
        observers.get(el)?.disconnect();
    },
};

// the card under the pointer lights up where the pointer is
const spot = (e: MouseEvent) => {
    const el = e.currentTarget as HTMLElement;
    const r = el.getBoundingClientRect();
    el.style.setProperty('--x', `${e.clientX - r.left}px`);
    el.style.setProperty('--y', `${e.clientY - r.top}px`);
};

onMounted(() => {
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) step.value = story.length - 1;
    else timer = window.setInterval(() => (step.value = (step.value + 1) % story.length), 2400);
});
onBeforeUnmount(() => {
    window.removeEventListener('scroll', onScroll);
    window.clearInterval(timer);
});
</script>

<template>
    <Head :title="`${appName} — ISP-র বিলিং, যেখানে ভুল লাইন কাটা হয় না`">
        <meta name="description" content="বাংলাদেশের ISP-র জন্য বিলিং ও সার্ভিস অটোমেশন: নিরাপদ অটো-সাসপেন্ড, পয়সার হিসাব, bKash/Nagad SMS থেকে পেমেন্ট মেলানো, প্রতি-ISP আলাদা ডাটাবেস।" />
        <meta property="og:title" :content="`${appName} — ISP-র বিলিং ও সার্ভিস অটোমেশন`" />
        <meta property="og:description" content="ভুল লাইন কাটা বন্ধ। হিসাব মেলে পয়সায়। ঝুঁকি ছাড়া শুরু করুন।" />
    </Head>

    <div class="min-h-screen overflow-x-clip bg-background text-foreground">
        <!-- Top bar: see-through over the dark hero, solid once the page moves -->
        <header class="fixed inset-x-0 top-0 z-30 text-white transition-colors duration-300" :class="scrolled || menu ? 'border-b border-white/10 bg-[#061417]/90 backdrop-blur-xl' : 'border-b border-transparent'">
            <div class="mx-auto flex max-w-6xl items-center justify-between gap-4 px-5 py-3.5">
                <a href="#top" class="flex items-center gap-2.5 font-bold">
                    <span class="grid size-8 place-items-center rounded-lg bg-gradient-to-br from-teal-300 to-emerald-500 text-[#04201c] shadow-lg shadow-teal-500/30"><Network class="size-[18px]" /></span>{{ appName }}
                </a>
                <nav class="hidden items-center gap-7 text-sm text-white/70 md:flex">
                    <a v-for="l in nav" :key="l.href" :href="l.href" class="transition-colors hover:text-white">{{ l.label }}</a>
                </nav>
                <div class="flex items-center gap-1.5">
                    <a href="#login" class="hidden rounded-lg px-3 py-1.5 text-sm text-white/80 transition-colors hover:bg-white/10 hover:text-white sm:block">লগইন</a>
                    <Link href="/register" class="rounded-lg bg-white px-3.5 py-1.5 text-sm font-semibold text-[#062a26] transition-transform hover:-translate-y-0.5">রেজিস্টার করুন</Link>
                    <button type="button" class="grid size-9 place-items-center rounded-lg hover:bg-white/10 md:hidden" :aria-expanded="menu" aria-label="মেনু" @click="menu = !menu">
                        <component :is="menu ? X : Menu" class="size-5" />
                    </button>
                </div>
            </div>
            <nav v-if="menu" class="grid gap-1 border-t border-white/10 px-5 py-3 text-sm md:hidden">
                <a v-for="l in [...nav, { href: '#login', label: 'লগইন' }]" :key="l.href" :href="l.href" class="rounded-lg px-2 py-2 text-white/80 hover:bg-white/10" @click="menu = false">{{ l.label }}</a>
            </nav>
        </header>

        <main id="top">
            <!-- Hero -->
            <section class="relative isolate overflow-hidden bg-[#061417] text-white">
                <div class="pointer-events-none absolute inset-0 -z-10" aria-hidden="true">
                    <div class="aurora absolute -left-40 -top-40 size-[34rem] rounded-full bg-teal-500/30 blur-[110px]"></div>
                    <div class="aurora aurora-slow absolute -right-32 top-24 size-[30rem] rounded-full bg-sky-500/20 blur-[110px]"></div>
                    <div class="aurora absolute bottom-[-14rem] left-1/3 size-[28rem] rounded-full bg-emerald-400/20 blur-[120px]"></div>
                    <div class="grid-fade absolute inset-0"></div>
                    <svg class="absolute inset-0 size-full opacity-40" viewBox="0 0 1200 760" preserveAspectRatio="xMidYMid slice" fill="none">
                        <g stroke="#5eead4" stroke-width="1" class="wires">
                            <path d="M-20 640 C 200 600, 260 470, 470 500 S 760 700, 1220 560" />
                            <path d="M-20 130 C 180 190, 330 40, 560 90 S 960 230, 1220 70" />
                            <path d="M180 780 C 300 620, 520 720, 640 610 S 900 380, 1220 410" />
                        </g>
                        <g fill="#99f6e4">
                            <circle cx="470" cy="500" r="3" /><circle cx="560" cy="90" r="3" /><circle cx="640" cy="610" r="3" /><circle cx="976" cy="178" r="3" /><circle cx="203" cy="571" r="3" />
                        </g>
                    </svg>
                </div>

                <div class="mx-auto grid max-w-6xl items-center gap-14 px-5 pb-20 pt-28 md:pt-36 lg:grid-cols-[1.08fr_0.92fr] lg:pb-28">
                    <div class="rise">
                        <p class="mb-6 inline-flex items-center gap-2.5 rounded-full border border-white/15 bg-white/5 px-3.5 py-1.5 text-xs text-teal-100 backdrop-blur">
                            <span class="relative flex size-2"><span class="absolute inline-flex size-full animate-ping rounded-full bg-teal-300 opacity-70 motion-reduce:hidden"></span><span class="relative inline-flex size-2 rounded-full bg-teal-300"></span></span>
                            বাংলাদেশের ISP-র জন্য, শুরু থেকেই বাংলায়
                        </p>
                        <h1 class="text-[2.6rem] font-extrabold leading-[1.28] sm:text-5xl lg:text-[3.6rem]">
                            ভুল লাইন কাটা বন্ধ।
                            <span class="shine block pb-1">হিসাব মেলে পয়সায়।</span>
                        </h1>
                        <p class="mt-6 max-w-xl text-lg leading-relaxed text-white/70">অটো-সাসপেন্ড ভরসা পায় তখনই, যখন সে জানে কখন থামতে হয়। বিলিং, পেমেন্ট মেলানো আর লাইন নিয়ন্ত্রণ — একসাথে, নিরাপত্তা-বেষ্টনীসহ।</p>
                        <div class="mt-9 flex flex-wrap items-center gap-3">
                            <Link href="/register" class="group inline-flex h-12 items-center gap-2 rounded-xl bg-gradient-to-r from-teal-300 to-emerald-400 px-6 font-semibold text-[#04201c] shadow-xl shadow-teal-500/25 transition hover:-translate-y-0.5 hover:shadow-teal-400/40">
                                বিনামূল্যে ট্রায়াল শুরু <ArrowRight class="size-4 transition-transform group-hover:translate-x-1" />
                            </Link>
                            <a href="#guards" class="inline-flex h-12 items-center rounded-xl border border-white/20 bg-white/5 px-6 font-medium backdrop-blur transition hover:bg-white/10">কীভাবে নিরাপদ?</a>
                        </div>
                        <ul class="mt-8 flex flex-wrap gap-x-6 gap-y-2 text-sm text-white/65">
                            <li class="flex items-center gap-2"><Check class="size-4 text-teal-300" />{{ trial }} দিনের ট্রায়াল</li>
                            <li class="flex items-center gap-2"><Check class="size-4 text-teal-300" />কার্ড লাগে না</li>
                            <li class="flex items-center gap-2"><Check class="size-4 text-teal-300" />শ্যাডো মোডে ঝুঁকিহীন</li>
                        </ul>
                    </div>

                    <!-- A moving illustration of the product. Marked as an example: the numbers are not real. -->
                    <div class="rise rise-late relative">
                        <div class="absolute -inset-6 -z-10 rounded-[2rem] bg-gradient-to-br from-teal-400/25 via-transparent to-sky-400/20 blur-2xl" aria-hidden="true"></div>
                        <div class="rounded-2xl border border-white/15 bg-white/[0.07] p-5 shadow-2xl shadow-black/40 backdrop-blur-xl">
                            <div class="flex items-center justify-between text-xs text-white/60">
                                <span class="flex items-center gap-1.5"><span class="size-2 rounded-full bg-rose-400/80"></span><span class="size-2 rounded-full bg-amber-300/80"></span><span class="size-2 rounded-full bg-emerald-400/80"></span><span class="ml-2">আজকের অবস্থা</span></span>
                                <span class="rounded-full border border-white/15 px-2 py-0.5">উদাহরণ</span>
                            </div>

                            <div class="mt-5 rounded-xl border border-white/10 bg-black/25 p-4">
                                <div class="flex items-center justify-between gap-3">
                                    <div class="flex items-center gap-3">
                                        <span class="grid size-11 place-items-center rounded-xl transition-colors duration-500" :class="now.status === 'চালু' ? 'bg-emerald-400/20 text-emerald-300' : 'bg-orange-400/20 text-orange-300'"><Wifi class="size-5" /></span>
                                        <div><p class="font-semibold">রহিম ব্রডব্যান্ড</p><p class="text-xs text-white/55">{{ now.note }}</p></div>
                                    </div>
                                    <span class="rounded-full px-3 py-1 text-xs font-semibold transition-colors duration-500" :class="now.status === 'চালু' ? 'bg-emerald-400 text-[#04201c]' : 'bg-orange-400/20 text-orange-200'">{{ now.status }}</span>
                                </div>
                                <div class="mt-4 grid grid-cols-4 gap-1.5" aria-hidden="true">
                                    <span v-for="(_, i) in story" :key="i" class="h-1 rounded-full transition-colors duration-500" :class="i <= step ? 'bg-teal-300' : 'bg-white/10'"></span>
                                </div>
                                <p class="mt-3 flex h-5 items-center gap-2 text-sm">
                                    <Transition name="swap" mode="out-in"><span :key="step" class="flex items-center gap-2 text-teal-100"><CheckCircle2 class="size-4 text-teal-300" />{{ now.event }}</span></Transition>
                                </p>
                            </div>

                            <div class="mt-4 grid grid-cols-3 gap-3 text-center">
                                <div class="rounded-xl border border-white/10 bg-white/5 p-3"><p class="text-2xl font-bold">৪১</p><p class="text-xs text-white/55">বকেয়া প্রার্থী</p></div>
                                <div class="rounded-xl border border-white/10 bg-white/5 p-3"><p class="text-2xl font-bold">৯</p><p class="text-xs text-white/55">প্রমিজ/অব্যাহতি</p></div>
                                <div class="rounded-xl border border-teal-300/40 bg-teal-300/10 p-3"><p class="text-2xl font-bold text-teal-200">৩২</p><p class="text-xs text-white/55">সীমিত হবে</p></div>
                            </div>

                            <div class="mt-4 rounded-xl border border-white/10 bg-black/20 p-4">
                                <p class="text-xs text-white/55">আদায়ের ধারা</p>
                                <div class="mt-3 flex h-16 items-end gap-1.5" aria-hidden="true">
                                    <span v-for="(h, i) in bars" :key="i" class="grow-bar flex-1 rounded-t bg-gradient-to-t from-teal-500/40 to-teal-200" :style="{ height: h + '%', animationDelay: `${400 + i * 60}ms` }"></span>
                                </div>
                            </div>
                        </div>
                        <div class="float absolute -right-3 -top-5 hidden items-center gap-2 rounded-xl border border-amber-300/30 bg-[#1c1a10]/90 px-3.5 py-2.5 text-xs text-amber-100 shadow-xl backdrop-blur sm:flex">
                            <Gauge class="size-4 text-amber-300" />অস্বাভাবিক বেশি? রান নিজে থামে
                        </div>
                        <div class="float float-late absolute -bottom-5 -left-4 hidden items-center gap-2 rounded-xl border border-white/15 bg-[#0b2024]/90 px-3.5 py-2.5 text-xs shadow-xl backdrop-blur sm:flex">
                            <MessageSquareText class="size-4 text-teal-300" /><span class="font-semibold text-teal-200">bKash ৳৮০০</span> → বিলে মিলেছে ✓
                        </div>
                    </div>
                </div>

                <!-- What is inside, drifting past -->
                <div class="marquee border-t border-white/10 bg-white/[0.03] py-4">
                    <div class="marquee-track flex w-max gap-10 text-sm text-white/55">
                        <template v-for="copy in 2" :key="copy">
                            <span v-for="item in ticker" :key="`${copy}-${item}`" class="flex items-center gap-10 whitespace-nowrap" :aria-hidden="copy === 2">{{ item }}<span class="size-1.5 rounded-full bg-teal-300/60"></span></span>
                        </template>
                    </div>
                </div>
            </section>

            <!-- Guards -->
            <section id="guards" class="mx-auto max-w-6xl scroll-mt-20 px-5 py-20 md:py-24">
                <div v-reveal class="mx-auto max-w-3xl text-center">
                    <p class="eyebrow">নিরাপদ সার্ভিস অটোমেশন</p>
                    <h2 class="mt-4 text-3xl font-bold leading-snug md:text-4xl md:leading-snug">সাধারণ টাইমার-ভিত্তিক সাসপেন্ড আন্দাজে কাটে। আমরা আগে জিজ্ঞেস করি: <span class="text-primary">কাটা ঠিক হচ্ছে তো?</span></h2>
                </div>
                <div class="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <article v-for="(g, i) in guards" :key="g.title" v-reveal="(i % 3) * 90" class="spot rounded-2xl border bg-card p-6" @mousemove="spot">
                        <span class="grid size-11 place-items-center rounded-xl bg-primary/10 text-primary"><component :is="g.icon" class="size-5" /></span>
                        <h3 class="mt-5 font-semibold">{{ g.title }}</h3>
                        <p class="mt-2 text-sm leading-relaxed text-muted-foreground">{{ g.text }}</p>
                    </article>
                </div>

                <!-- The ladder a late bill climbs -->
                <div v-reveal class="mt-6 rounded-2xl border bg-card p-6 md:p-8">
                    <p class="font-semibold">একটা বকেয়া বিলের যাত্রা <span class="font-normal text-muted-foreground">(দিন আপনি ঠিক করেন)</span></p>
                    <ol class="relative mt-7 grid gap-6 sm:grid-cols-4">
                        <span class="absolute left-0 right-0 top-[7px] hidden h-0.5 bg-gradient-to-r from-teal-500 via-amber-500 to-rose-500 opacity-40 sm:block" aria-hidden="true"></span>
                        <li v-for="l in ladder" :key="l.title" class="relative flex gap-3 sm:block">
                            <span class="mt-1 block size-4 shrink-0 rounded-full ring-4 ring-card sm:mt-0" :class="l.dot"></span>
                            <div class="sm:mt-4"><p class="font-semibold">{{ l.title }}</p><p class="mt-1 text-sm text-muted-foreground">{{ l.text }}</p></div>
                        </li>
                    </ol>
                </div>
            </section>

            <!-- Features -->
            <section id="features" class="scroll-mt-16 border-y bg-card/60">
                <div class="mx-auto max-w-6xl px-5 py-20 md:py-24">
                    <div v-reveal class="max-w-2xl">
                        <p class="eyebrow">যা এখনই চালু</p>
                        <h2 class="mt-4 text-3xl font-bold md:text-4xl">বিলিং থেকে লাইন পর্যন্ত, একটাই হিসাব</h2>
                    </div>

                    <div class="mt-12 grid gap-4 lg:grid-cols-2">
                        <article v-reveal class="spot flex flex-col rounded-2xl border bg-background p-6 md:p-8" @mousemove="spot">
                            <span class="grid size-11 place-items-center rounded-xl bg-primary/10 text-primary"><ScrollText class="size-5" /></span>
                            <h3 class="mt-5 text-xl font-semibold">পয়সার হিসাব, ডাবল-এন্ট্রি</h3>
                            <p class="mt-2 text-sm leading-relaxed text-muted-foreground">সব টাকা পূর্ণসংখ্যার পয়সায়। কোনো দশমিক ভুল নেই। প্রতিটা এন্ট্রি জার্নালে, প্রতিদিন চেইন যাচাই।</p>
                            <div class="mt-auto pt-6">
                                <div class="overflow-hidden rounded-xl border bg-card text-sm" aria-label="জার্নালের উদাহরণ">
                                    <div class="grid grid-cols-[1fr_5.5rem_5.5rem] bg-muted px-4 py-2 text-xs text-muted-foreground"><span>জার্নাল (উদাহরণ)</span><span class="text-right">ডেবিট</span><span class="text-right">ক্রেডিট</span></div>
                                    <div class="grid grid-cols-[1fr_5.5rem_5.5rem] px-4 py-2.5"><span>bKash মার্চেন্ট</span><span class="text-right">৳৮০০.০০</span><span class="text-right text-muted-foreground">—</span></div>
                                    <div class="grid grid-cols-[1fr_5.5rem_5.5rem] border-t px-4 py-2.5"><span>গ্রাহকের পাওনা</span><span class="text-right text-muted-foreground">—</span><span class="text-right">৳৮০০.০০</span></div>
                                    <div class="flex items-center gap-2 border-t bg-primary/5 px-4 py-2.5 text-xs font-medium text-primary"><CheckCircle2 class="size-4" />দুই দিক সমান</div>
                                </div>
                            </div>
                        </article>

                        <article v-reveal="100" class="spot flex flex-col rounded-2xl border bg-background p-6 md:p-8" @mousemove="spot">
                            <span class="grid size-11 place-items-center rounded-xl bg-primary/10 text-primary"><MessageSquareText class="size-5" /></span>
                            <h3 class="mt-5 text-xl font-semibold">bKash/Nagad SMS থেকে পেমেন্ট মেলানো</h3>
                            <p class="mt-2 text-sm leading-relaxed text-muted-foreground">মার্চেন্ট নম্বরের SMS ফরওয়ার্ড হলে সঠিক গ্রাহকের বিলে নিজে বসে যায়। না মিললে আলাদা তালিকায় রাখে।</p>
                            <div class="mt-auto space-y-2 pt-6 text-sm">
                                <p class="max-w-[85%] rounded-2xl rounded-bl-sm bg-muted px-4 py-3">৳৮০০ পেমেন্ট পেয়েছেন 017XX-XXX001 থেকে।</p>
                                <p class="ml-auto flex w-fit max-w-[85%] items-center gap-2 rounded-2xl rounded-br-sm bg-primary px-4 py-3 text-primary-foreground"><CheckCircle2 class="size-4 shrink-0" />রহিম ব্রডব্যান্ডের বিলে বসানো হলো</p>
                                <p class="text-right text-xs text-muted-foreground">উদাহরণ</p>
                            </div>
                        </article>
                    </div>

                    <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <article v-for="(f, i) in features" :key="f.title" v-reveal="i * 80" class="spot rounded-2xl border bg-background p-6" @mousemove="spot">
                            <span class="grid size-11 place-items-center rounded-xl bg-primary/10 text-primary"><component :is="f.icon" class="size-5" /></span>
                            <h3 class="mt-5 font-semibold">{{ f.title }}</h3>
                            <p class="mt-2 text-sm leading-relaxed text-muted-foreground">{{ f.text }}</p>
                        </article>
                    </div>
                </div>
            </section>

            <!-- How -->
            <section id="how" class="mx-auto max-w-6xl scroll-mt-20 px-5 py-20 md:py-24">
                <div v-reveal class="text-center">
                    <p class="eyebrow">শুরু করবেন যেভাবে</p>
                    <h2 class="mt-4 text-3xl font-bold md:text-4xl">তিন ধাপে, কোনো ঝুঁকি ছাড়া</h2>
                </div>
                <div class="relative mt-14 grid gap-10 md:grid-cols-3 md:gap-6">
                    <span class="absolute left-[16%] right-[16%] top-7 hidden border-t-2 border-dashed border-primary/30 md:block" aria-hidden="true"></span>
                    <div v-for="(s, i) in steps" :key="s.n" v-reveal="i * 120" class="relative text-center">
                        <span class="mx-auto grid size-14 place-items-center rounded-2xl bg-gradient-to-br from-teal-400 to-emerald-600 text-xl font-bold text-white shadow-lg shadow-teal-600/25">{{ s.n }}</span>
                        <h3 class="mt-5 text-lg font-semibold">{{ s.title }}</h3>
                        <p class="mx-auto mt-2 max-w-xs text-sm leading-relaxed text-muted-foreground">{{ s.text }}</p>
                    </div>
                </div>
            </section>

            <!-- Security -->
            <section class="relative isolate overflow-hidden bg-[#061417] text-white">
                <div class="pointer-events-none absolute -right-40 -top-24 -z-10 size-[30rem] rounded-full bg-teal-500/20 blur-[110px]" aria-hidden="true"></div>
                <div class="mx-auto grid max-w-6xl items-center gap-12 px-5 py-20 md:py-24 lg:grid-cols-2">
                    <div v-reveal>
                        <p class="eyebrow eyebrow-dark">ডাটা ও নিরাপত্তা</p>
                        <h2 class="mt-4 text-3xl font-bold leading-snug md:text-4xl">আপনার গ্রাহকের তথ্য শুধু আপনার</h2>
                        <p class="mt-3 text-white/70">অনেকে এক ডাটাবেসে সবার তথ্য রাখে। আমরা প্রতিটা ISP-কে আলাদা ডাটাবেস দিই।</p>
                        <div class="mt-8 grid max-w-md grid-cols-3 gap-3" aria-hidden="true">
                            <div v-for="isp in ['ISP ক', 'ISP খ', 'ISP গ']" :key="isp" class="rounded-2xl border border-white/10 bg-white/5 p-4 text-center">
                                <Database class="mx-auto size-7 text-teal-300" />
                                <p class="mt-2 text-sm">{{ isp }}</p>
                                <p class="mt-1 flex items-center justify-center gap-1 text-[11px] text-white/50"><LockKeyhole class="size-3" />আলাদা</p>
                            </div>
                        </div>
                    </div>
                    <ul class="space-y-4">
                        <li v-for="(s, i) in security" :key="i" v-reveal="i * 100" class="flex gap-4 rounded-2xl border border-white/10 bg-white/5 p-5 text-sm">
                            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-teal-300/15 text-teal-300"><component :is="s.icon" class="size-5" /></span>
                            <span class="self-center leading-relaxed text-white/85">{{ s.text }}</span>
                        </li>
                    </ul>
                </div>
            </section>

            <!-- Honest roadmap -->
            <section class="border-b bg-card/60">
                <div v-reveal class="mx-auto max-w-6xl px-5 py-12 text-center">
                    <h2 class="text-xl font-bold">শীঘ্রই আসছে</h2>
                    <p class="mt-1 text-sm text-muted-foreground">এগুলো এখনো পুরোপুরি তৈরি বা যাচাই হয়নি — হয়ে গেলে এখান থেকে সরে যাবে।</p>
                    <div class="mt-5 flex flex-wrap justify-center gap-2"><span v-for="s in soon" :key="s" class="rounded-full border border-dashed bg-background px-4 py-1.5 text-sm">{{ s }}</span></div>
                </div>
            </section>

            <!-- FAQ -->
            <section id="faq" class="mx-auto max-w-3xl scroll-mt-20 px-5 py-20">
                <h2 v-reveal class="text-center text-3xl font-bold md:text-4xl">প্রশ্নোত্তর</h2>
                <div class="mt-10 space-y-3">
                    <div v-for="(f, i) in faqs" :key="f.q" class="rounded-2xl border bg-card transition-shadow" :class="open === i ? 'border-primary/40 shadow-lg shadow-primary/5' : ''">
                        <button type="button" class="flex w-full items-center justify-between gap-4 px-5 py-4 text-left font-medium" :aria-expanded="open === i" @click="open = open === i ? null : i">
                            {{ f.q }}<Plus class="size-5 shrink-0 text-primary transition-transform duration-300" :class="open === i ? 'rotate-45' : ''" />
                        </button>
                        <p v-if="open === i" class="px-5 pb-5 text-sm leading-relaxed text-muted-foreground">{{ f.a }}</p>
                    </div>
                </div>
            </section>

            <!-- Call to action and sign-in -->
            <section id="login" class="mx-auto max-w-6xl scroll-mt-20 px-5 pb-20">
                <div v-reveal class="relative isolate grid items-center gap-8 overflow-hidden rounded-3xl bg-gradient-to-br from-teal-800 via-teal-900 to-[#061417] p-7 text-white md:grid-cols-2 md:p-12">
                    <div class="grid-fade pointer-events-none absolute inset-0 -z-10" aria-hidden="true"></div>
                    <div class="pointer-events-none absolute -left-20 -top-20 -z-10 size-72 rounded-full bg-teal-300/25 blur-3xl" aria-hidden="true"></div>
                    <div>
                        <h2 class="text-3xl font-bold leading-snug">আজই আপনার ISP-র আবেদন জমা দিন</h2>
                        <p class="mt-3 text-white/75">ইমেইল নিশ্চিত করুন, আমরা যাচাই করে অনুমোদন দিলেই আপনার ঠিকানা তৈরি।</p>
                        <Link href="/register" class="group mt-7 inline-flex h-12 items-center gap-2 rounded-xl bg-white px-6 font-semibold text-[#062a26] transition hover:-translate-y-0.5">রেজিস্টার করুন <ArrowRight class="size-4 transition-transform group-hover:translate-x-1" /></Link>
                    </div>
                    <form class="rounded-2xl border border-white/15 bg-white/10 p-6 backdrop-blur" @submit.prevent="go">
                        <p class="font-semibold">আগে থেকেই আছেন? লগইন করুন</p>
                        <p class="mt-1 text-xs text-white/70">আপনার ISP-র ঠিকানা লিখুন</p>
                        <div class="mt-4 flex items-center rounded-xl bg-white pr-3 text-slate-900 focus-within:ring-2 focus-within:ring-teal-300">
                            <input v-model="slug" class="h-11 w-full min-w-0 rounded-xl border-0 bg-transparent px-3 text-sm outline-none focus:ring-0" placeholder="আপনার-ঠিকানা" autocapitalize="none" autocomplete="off" aria-label="ISP ঠিকানা" />
                            <span class="whitespace-nowrap text-sm text-slate-500">.{{ baseDomain }}</span>
                        </div>
                        <Button class="mt-3 h-11 w-full rounded-xl" variant="secondary" :disabled="slug.trim() === ''">লগইন পাতায় যান</Button>
                    </form>
                </div>
            </section>
        </main>

        <footer class="border-t bg-card/60">
            <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-3 px-5 py-7 text-sm text-muted-foreground">
                <span class="flex items-center gap-2"><Network class="size-4 text-primary" />© {{ new Date().getFullYear() }} {{ appName }}</span>
                <span class="flex items-center gap-5"><a href="#features" class="hover:text-foreground">ফিচার</a><Link href="/register" class="hover:text-foreground">রেজিস্টার</Link><a href="#faq" class="hover:text-foreground">প্রশ্নোত্তর</a></span>
            </div>
        </footer>
    </div>
</template>

<style scoped>
.eyebrow {
    display: inline-block;
    border-radius: 9999px;
    background: hsl(var(--primary) / 0.1);
    padding: 0.35rem 0.9rem;
    font-size: 0.8rem;
    font-weight: 600;
    color: hsl(var(--primary));
}
.eyebrow-dark {
    background: rgb(94 234 212 / 0.14);
    color: rgb(153 246 228);
}

.shine {
    background: linear-gradient(100deg, #5eead4 20%, #ecfeff 40%, #6ee7b7 60%, #5eead4 80%);
    background-size: 250% 100%;
    -webkit-background-clip: text;
    background-clip: text;
    color: transparent;
    animation: shine 7s linear infinite;
}

.grid-fade {
    background-image: linear-gradient(rgb(255 255 255 / 0.05) 1px, transparent 1px), linear-gradient(90deg, rgb(255 255 255 / 0.05) 1px, transparent 1px);
    background-size: 48px 48px;
    -webkit-mask-image: radial-gradient(ellipse at 50% 30%, black 20%, transparent 75%);
    mask-image: radial-gradient(ellipse at 50% 30%, black 20%, transparent 75%);
}

.aurora {
    animation: drift 14s ease-in-out infinite alternate;
}
.aurora-slow {
    animation-duration: 22s;
}

.wires path {
    stroke-dasharray: 3 12;
    animation: flow 2.4s linear infinite;
}

.rise {
    animation: rise 0.8s cubic-bezier(0.2, 0.7, 0.2, 1) both;
}
.rise-late {
    animation-delay: 0.18s;
}

.float {
    animation: float 5s ease-in-out infinite;
}
.float-late {
    animation-delay: -2.5s;
}

.grow-bar {
    transform-origin: bottom;
    animation: grow 0.7s cubic-bezier(0.2, 0.7, 0.2, 1) both;
}

.marquee {
    overflow: hidden;
    -webkit-mask-image: linear-gradient(90deg, transparent, black 8%, black 92%, transparent);
    mask-image: linear-gradient(90deg, transparent, black 8%, black 92%, transparent);
}
.marquee-track {
    animation: marquee 38s linear infinite;
}
.marquee:hover .marquee-track {
    animation-play-state: paused;
}

.spot {
    position: relative;
    transition:
        opacity 0.6s ease,
        transform 0.35s ease,
        border-color 0.35s ease,
        box-shadow 0.35s ease;
}
.spot::before {
    content: '';
    position: absolute;
    inset: 0;
    border-radius: inherit;
    background: radial-gradient(240px circle at var(--x, 50%) var(--y, 0%), hsl(var(--primary) / 0.12), transparent 70%);
    opacity: 0;
    transition: opacity 0.35s ease;
    pointer-events: none;
}
.spot:hover {
    transform: translateY(-4px);
    border-color: hsl(var(--primary) / 0.4);
    box-shadow: 0 18px 40px -22px hsl(var(--primary) / 0.45);
}
.spot:hover::before {
    opacity: 1;
}

.reveal {
    opacity: 0;
    translate: 0 24px;
    transition:
        opacity 0.6s ease,
        translate 0.6s ease,
        transform 0.35s ease,
        box-shadow 0.35s ease;
}
.reveal-in {
    opacity: 1;
    translate: 0 0;
}

.swap-enter-active,
.swap-leave-active {
    transition:
        opacity 0.25s ease,
        translate 0.25s ease;
}
.swap-enter-from {
    opacity: 0;
    translate: 0 8px;
}
.swap-leave-to {
    opacity: 0;
    translate: 0 -8px;
}

@keyframes shine {
    to {
        background-position: -250% 0;
    }
}
@keyframes drift {
    to {
        transform: translate3d(60px, 40px, 0) scale(1.12);
    }
}
@keyframes flow {
    to {
        stroke-dashoffset: -30;
    }
}
@keyframes rise {
    from {
        opacity: 0;
        transform: translateY(26px);
    }
}
@keyframes float {
    50% {
        transform: translateY(-9px);
    }
}
@keyframes grow {
    from {
        transform: scaleY(0);
    }
}
@keyframes marquee {
    to {
        transform: translateX(-50%);
    }
}

@media (prefers-reduced-motion: reduce) {
    .shine,
    .aurora,
    .wires path,
    .rise,
    .float,
    .grow-bar,
    .marquee-track {
        animation: none;
    }
}
</style>
