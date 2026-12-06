<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    ArrowRight,
    Banknote,
    BellRing,
    Check,
    Database,
    Gauge,
    HandCoins,
    History,
    KeyRound,
    LockKeyhole,
    MessageSquareText,
    Network,
    ScrollText,
    ShieldCheck,
    Timer,
    UsersRound,
} from 'lucide-vue-next';
import { ref } from 'vue';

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

const guards = [
    { icon: Gauge, title: 'ব্লাস্ট-রেডিয়াস সীমা', text: 'একদিনে স্বাভাবিকের চেয়ে অনেক বেশি লাইন কাটতে গেলে রান নিজে থেমে যায়। আপনি প্রিভিউ দেখে অনুমোদন দেন।' },
    { icon: Banknote, title: 'পেমেন্ট ফিড ঠিক না থাকলে কাটে না', text: 'SMS-ফরওয়ার্ডার অফলাইন বা চেইন ভাঙা থাকলে সাসপেন্ড বন্ধ। না পাওয়া পেমেন্টের জন্য গ্রাহক শাস্তি পায় না।' },
    { icon: HandCoins, title: 'প্রমিজ-টু-পে ও অব্যাহতি', text: 'কথা দেওয়া তারিখ পর্যন্ত লাইন চালু। VIP বা চলমান আলোচনার গ্রাহককে নির্দিষ্ট মেয়াদে বাদ রাখা যায়।' },
    { icon: BellRing, title: 'আগে সতর্কতা, কাল কারা কাটবে তার তালিকা', text: 'কাটার আগে SMS সতর্কতা যায়। আগের দিনই দেখতে পারেন কাল কাদের লাইন সীমিত হবে।' },
    { icon: Timer, title: 'ধাপে ধাপে: সীমিত → বন্ধ', text: 'প্রথমে সীমিত গতি ও "বিল দিন" পেজ, কয়েক দিন পর বন্ধ। ধাপ ও দিন আপনি ঠিক করেন।' },
    { icon: History, title: 'প্রতিটা সিদ্ধান্তের কারণ লেখা', text: 'কেন লাইন সীমিত, কখন, কে করেছে — সব টাইমলাইনে। পেমেন্ট এলে নিজে থেকে চালু।' },
];

const features = [
    { icon: ScrollText, title: 'পয়সার হিসাব, ডাবল-এন্ট্রি', text: 'সব টাকা পূর্ণসংখ্যার পয়সায়। কোনো দশমিক ভুল নেই। প্রতিটা এন্ট্রি জার্নালে, প্রতিদিন চেইন যাচাই।' },
    { icon: MessageSquareText, title: 'bKash/Nagad SMS থেকে পেমেন্ট মেলানো', text: 'মার্চেন্ট নম্বরের SMS ফরওয়ার্ড হলে সঠিক গ্রাহকের বিলে নিজে বসে যায়। না মিললে আলাদা তালিকায় রাখে।' },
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

const soon = ['bKash/Nagad অনলাইন গেটওয়ে', 'গ্রাহক পোর্টাল ও মোবাইল অ্যাপ', 'রিসেলার ও কালেক্টর অ্যাপ', 'সম্পূর্ণ টিকেট/SLA', 'ইনভেন্টরি ও সরল অ্যাকাউন্টিং', 'OLT/ONU ও হটস্পট'];

const faqs = [
    { q: 'আমার পুরোনো সফটওয়্যারের ডাটা কি আনা যাবে?', a: 'গ্রাহকের তালিকা এক্সেল/CSV থেকে ইমপোর্ট করা যায়, ভুল সারি আলাদা দেখায়। শ্যাডো মোডে পুরোনো সিস্টেম চালু রেখেই পাশাপাশি মিলিয়ে দেখা যায়।' },
    { q: 'ভুল করে গ্রাহকের লাইন কেটে গেলে?', a: 'সেজন্যই এতগুলো গার্ড। তবু কাটা হলে পেমেন্ট বা অনুমোদনের সাথে সাথে লাইন নিজে চালু হয়, আর টাইমলাইনে কারণ দেখা যায়।' },
    { q: 'আমার ডাটা কি নিরাপদ?', a: 'প্রতিটা ISP-র ডাটাবেস আলাদা, সংবেদনশীল তথ্য এনক্রিপ্টেড, সব কাজের অডিট লগ আছে। নিয়মিত ব্যাকআপ ও রিস্টোর কমান্ড আছে।' },
    { q: 'মূল্য কত?', a: 'প্ল্যান ও মূল্য এখনো চূড়ান্ত হয়নি। ট্রায়ালে সব ব্যবহার করে দেখতে পারবেন, কোনো কার্ড লাগবে না।' },
    { q: 'কোন ফিচারগুলো এখনো আসেনি?', a: 'নিচের "শীঘ্রই আসছে" তালিকা দেখুন। যা তালিকায় নেই তা এখনই চালু।' },
];

const open = ref<number | null>(0);
</script>

<template>
    <Head :title="`${appName} — ISP-র বিলিং, যেখানে ভুল লাইন কাটা হয় না`">
        <meta name="description" content="বাংলাদেশের ISP-র জন্য বিলিং ও সার্ভিস অটোমেশন: নিরাপদ অটো-সাসপেন্ড, পয়সার হিসাব, bKash/Nagad SMS থেকে পেমেন্ট মেলানো, প্রতি-ISP আলাদা ডাটাবেস।" />
        <meta property="og:title" :content="`${appName} — ISP-র বিলিং ও সার্ভিস অটোমেশন`" />
        <meta property="og:description" content="ভুল লাইন কাটা বন্ধ। হিসাব মেলে পয়সায়। ঝুঁকি ছাড়া শুরু করুন।" />
    </Head>

    <div class="min-h-screen bg-background text-foreground [background-image:linear-gradient(hsl(var(--border)/0.45)_1px,transparent_1px),linear-gradient(90deg,hsl(var(--border)/0.45)_1px,transparent_1px)] [background-size:44px_44px]">
        <!-- Top bar -->
        <header class="sticky top-0 z-20 border-b bg-background/85 backdrop-blur">
            <div class="mx-auto flex max-w-6xl items-center justify-between gap-4 px-5 py-3">
                <a href="#top" class="flex items-center gap-2 font-bold">
                    <span class="grid size-7 place-items-center rounded-md bg-primary text-primary-foreground"><Network class="size-4" /></span>{{ appName }}
                </a>
                <nav class="hidden items-center gap-6 text-sm text-muted-foreground md:flex">
                    <a href="#guards" class="hover:text-foreground">নিরাপদ সাসপেন্ড</a>
                    <a href="#features" class="hover:text-foreground">ফিচার</a>
                    <a href="#how" class="hover:text-foreground">শুরু করবেন যেভাবে</a>
                    <a href="#faq" class="hover:text-foreground">প্রশ্নোত্তর</a>
                </nav>
                <div class="flex items-center gap-2">
                    <Button variant="ghost" size="sm" as-child><a href="#login">লগইন</a></Button>
                    <Button size="sm" as-child><Link href="/register">রেজিস্টার করুন</Link></Button>
                </div>
            </div>
        </header>

        <main id="top">
            <!-- Hero -->
            <section class="mx-auto grid max-w-6xl items-center gap-12 px-5 py-16 md:py-24 lg:grid-cols-[1.05fr_0.95fr]">
                <div>
                    <p class="mb-4 inline-flex items-center gap-2 rounded-full border bg-card px-3 py-1 text-xs text-muted-foreground"><span class="size-1.5 rounded-full bg-primary"></span>বাংলাদেশের ISP-র জন্য, শুরু থেকেই বাংলায়</p>
                    <h1 class="text-4xl font-extrabold leading-[1.25] tracking-tight md:text-5xl">ভুল লাইন কাটা বন্ধ।<br /><span class="text-primary">হিসাব মেলে পয়সায়।</span></h1>
                    <p class="mt-5 max-w-xl text-lg leading-relaxed text-muted-foreground">অটো-সাসপেন্ড ভরসা পায় তখনই, যখন সে জানে কখন থামতে হয়। বিলিং, পেমেন্ট মেলানো আর লাইন নিয়ন্ত্রণ — একসাথে, নিরাপত্তা-বেষ্টনীসহ।</p>
                    <div class="mt-8 flex flex-wrap items-center gap-3">
                        <Button size="lg" as-child><Link href="/register">বিনামূল্যে ট্রায়াল শুরু <ArrowRight class="ml-1 size-4" /></Link></Button>
                        <Button size="lg" variant="outline" as-child><a href="#guards">কীভাবে নিরাপদ?</a></Button>
                    </div>
                    <ul class="mt-6 flex flex-wrap gap-x-5 gap-y-1 text-sm text-muted-foreground">
                        <li class="flex items-center gap-1.5"><Check class="size-4 text-primary" />{{ trial }} দিনের ট্রায়াল</li>
                        <li class="flex items-center gap-1.5"><Check class="size-4 text-primary" />কার্ড লাগে না</li>
                        <li class="flex items-center gap-1.5"><Check class="size-4 text-primary" />শ্যাডো মোডে ঝুঁকিহীন</li>
                    </ul>
                </div>

                <!-- An illustration of the run screen. Marked as an example: the numbers are not real. -->
                <div class="relative">
                    <div class="rounded-xl border bg-card p-5 shadow-sm">
                        <div class="flex items-center justify-between text-xs text-muted-foreground"><span>আজকের সাসপেন্ড রান</span><span class="rounded bg-muted px-2 py-0.5">উদাহরণ</span></div>
                        <div class="mt-4 grid grid-cols-3 gap-3 text-center">
                            <div class="rounded-lg border p-3"><p class="font-mono text-2xl font-bold">৪১</p><p class="text-xs text-muted-foreground">বকেয়া প্রার্থী</p></div>
                            <div class="rounded-lg border p-3"><p class="font-mono text-2xl font-bold">৯</p><p class="text-xs text-muted-foreground">প্রমিজ/অব্যাহতি</p></div>
                            <div class="rounded-lg border border-primary/50 bg-primary/5 p-3"><p class="font-mono text-2xl font-bold text-primary">৩২</p><p class="text-xs text-muted-foreground">সীমিত হবে</p></div>
                        </div>
                        <div class="mt-4 rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
                            <p class="flex items-center gap-2 font-medium"><Gauge class="size-4" />অনুমোদনের অপেক্ষায়</p>
                            <p class="mt-1 text-xs text-muted-foreground">স্বাভাবিকের (গড় ১৮) চেয়ে অনেক বেশি। রান থেমে আছে — প্রিভিউ দেখে সিদ্ধান্ত নিন।</p>
                        </div>
                        <ul class="mt-4 divide-y text-sm">
                            <li class="flex items-center justify-between py-2"><span>রহিম ব্রডব্যান্ড · ৳৮০০</span><span class="rounded-full bg-primary/10 px-2 py-0.5 text-xs text-primary">সীমিত হবে</span></li>
                            <li class="flex items-center justify-between py-2"><span>সুমন · ৳১,২০০</span><span class="rounded-full bg-muted px-2 py-0.5 text-xs">প্রমিজ ১২ তারিখ</span></li>
                            <li class="flex items-center justify-between py-2"><span>করিম এন্টারপ্রাইজ · ৳২,৫০০</span><span class="rounded-full bg-muted px-2 py-0.5 text-xs">অব্যাহতি</span></li>
                        </ul>
                    </div>
                    <div class="absolute -bottom-4 -left-4 hidden rounded-lg border bg-card px-3 py-2 text-xs shadow-sm sm:block"><span class="font-mono font-semibold text-primary">bKash ৳৮০০</span> → রহিম ব্রডব্যান্ড · মিলেছে ✓</div>
                </div>
            </section>

            <!-- Guards -->
            <section id="guards" class="border-y bg-card/60">
                <div class="mx-auto max-w-6xl px-5 py-16">
                    <p class="text-sm font-medium text-primary">নিরাপদ সার্ভিস অটোমেশন</p>
                    <h2 class="mt-2 max-w-2xl text-3xl font-bold leading-snug">সাধারণ টাইমার-ভিত্তিক সাসপেন্ড আন্দাজে কাটে। আমরা আগে জিজ্ঞেস করি: কাটা ঠিক হচ্ছে তো?</h2>
                    <div class="mt-10 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <div v-for="g in guards" :key="g.title" class="rounded-xl border bg-background p-5">
                            <component :is="g.icon" class="size-5 text-primary" />
                            <h3 class="mt-3 font-semibold">{{ g.title }}</h3>
                            <p class="mt-1.5 text-sm leading-relaxed text-muted-foreground">{{ g.text }}</p>
                        </div>
                    </div>

                    <!-- The ladder a late bill climbs -->
                    <div class="mt-12 rounded-xl border bg-background p-6">
                        <p class="text-sm font-medium">একটা বকেয়া বিলের যাত্রা <span class="text-muted-foreground">(দিন আপনি ঠিক করেন)</span></p>
                        <ol class="mt-5 grid gap-4 text-sm sm:grid-cols-4">
                            <li class="border-l-2 border-primary pl-3"><p class="font-semibold">বিল ইস্যু</p><p class="text-muted-foreground">SMS ও "বিল দিন" লিংক</p></li>
                            <li class="border-l-2 border-amber-500 pl-3"><p class="font-semibold">গ্রেস শেষ</p><p class="text-muted-foreground">সতর্কতা SMS, আগের দিন তালিকা</p></li>
                            <li class="border-l-2 border-orange-500 pl-3"><p class="font-semibold">সীমিত</p><p class="text-muted-foreground">কম গতি, শুধু পেমেন্ট পেজ খোলে</p></li>
                            <li class="border-l-2 border-destructive pl-3"><p class="font-semibold">বন্ধ</p><p class="text-muted-foreground">নির্দিষ্ট দিন পর; পেমেন্টে সাথে সাথে চালু</p></li>
                        </ol>
                    </div>
                </div>
            </section>

            <!-- Features -->
            <section id="features" class="mx-auto max-w-6xl px-5 py-16">
                <p class="text-sm font-medium text-primary">যা এখনই চালু</p>
                <h2 class="mt-2 text-3xl font-bold">বিলিং থেকে লাইন পর্যন্ত, একটাই হিসাব</h2>
                <div class="mt-10 grid gap-x-8 gap-y-8 sm:grid-cols-2 lg:grid-cols-3">
                    <div v-for="f in features" :key="f.title" class="flex gap-4">
                        <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><component :is="f.icon" class="size-5" /></span>
                        <div><h3 class="font-semibold">{{ f.title }}</h3><p class="mt-1 text-sm leading-relaxed text-muted-foreground">{{ f.text }}</p></div>
                    </div>
                </div>
            </section>

            <!-- How -->
            <section id="how" class="border-y bg-card/60">
                <div class="mx-auto max-w-6xl px-5 py-16">
                    <p class="text-sm font-medium text-primary">শুরু করবেন যেভাবে</p>
                    <h2 class="mt-2 text-3xl font-bold">তিন ধাপে, কোনো ঝুঁকি ছাড়া</h2>
                    <div class="mt-10 grid gap-6 md:grid-cols-3">
                        <div v-for="s in steps" :key="s.n" class="rounded-xl border bg-background p-6">
                            <span class="grid size-9 place-items-center rounded-full bg-primary font-bold text-primary-foreground">{{ s.n }}</span>
                            <h3 class="mt-4 font-semibold">{{ s.title }}</h3>
                            <p class="mt-1.5 text-sm leading-relaxed text-muted-foreground">{{ s.text }}</p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Security -->
            <section class="mx-auto grid max-w-6xl gap-10 px-5 py-16 lg:grid-cols-2">
                <div>
                    <p class="text-sm font-medium text-primary">ডাটা ও নিরাপত্তা</p>
                    <h2 class="mt-2 text-3xl font-bold leading-snug">আপনার গ্রাহকের তথ্য শুধু আপনার</h2>
                    <p class="mt-3 text-muted-foreground">অনেকে এক ডাটাবেসে সবার তথ্য রাখে। আমরা প্রতিটা ISP-কে আলাদা ডাটাবেস দিই।</p>
                </div>
                <ul class="space-y-4">
                    <li v-for="(s, i) in security" :key="i" class="flex gap-4 rounded-xl border bg-card p-4 text-sm">
                        <component :is="s.icon" class="mt-0.5 size-5 shrink-0 text-primary" /><span class="leading-relaxed">{{ s.text }}</span>
                    </li>
                </ul>
            </section>

            <!-- Honest roadmap -->
            <section class="border-y bg-card/60">
                <div class="mx-auto max-w-6xl px-5 py-12">
                    <h2 class="text-xl font-bold">শীঘ্রই আসছে</h2>
                    <p class="mt-1 text-sm text-muted-foreground">এগুলো এখনো তৈরি হয়নি — তৈরি হলে এখানে থেকে সরে যাবে।</p>
                    <div class="mt-4 flex flex-wrap gap-2"><span v-for="s in soon" :key="s" class="rounded-full border bg-background px-3 py-1 text-sm">{{ s }}</span></div>
                </div>
            </section>

            <!-- FAQ -->
            <section id="faq" class="mx-auto max-w-3xl px-5 py-16">
                <h2 class="text-3xl font-bold">প্রশ্নোত্তর</h2>
                <div class="mt-8 divide-y rounded-xl border bg-card">
                    <div v-for="(f, i) in faqs" :key="f.q">
                        <button type="button" class="flex w-full items-center justify-between gap-4 px-5 py-4 text-left font-medium" :aria-expanded="open === i" @click="open = open === i ? null : i">
                            {{ f.q }}<span class="text-xl text-muted-foreground">{{ open === i ? '−' : '+' }}</span>
                        </button>
                        <p v-if="open === i" class="px-5 pb-4 text-sm leading-relaxed text-muted-foreground">{{ f.a }}</p>
                    </div>
                </div>
            </section>

            <!-- Call to action and sign-in -->
            <section id="login" class="mx-auto max-w-6xl px-5 pb-20">
                <div class="grid gap-6 rounded-2xl border bg-primary p-8 text-primary-foreground md:grid-cols-2 md:p-10">
                    <div>
                        <h2 class="text-2xl font-bold leading-snug">আজই আপনার ISP-র আবেদন জমা দিন</h2>
                        <p class="mt-2 text-sm opacity-90">ইমেইল নিশ্চিত করুন, আমরা যাচাই করে অনুমোদন দিলেই আপনার ঠিকানা তৈরি।</p>
                        <Button class="mt-5" variant="secondary" size="lg" as-child><Link href="/register">রেজিস্টার করুন</Link></Button>
                    </div>
                    <form class="rounded-xl bg-background/10 p-5" @submit.prevent="go">
                        <p class="font-semibold">আগে থেকেই আছেন? লগইন করুন</p>
                        <p class="mt-1 text-xs opacity-90">আপনার ISP-র ঠিকানা লিখুন</p>
                        <div class="mt-3 flex items-center gap-2">
                            <Input v-model="slug" class="bg-background text-foreground" placeholder="আপনার-ঠিকানা" autocapitalize="none" autocomplete="off" aria-label="ISP ঠিকানা" />
                            <span class="whitespace-nowrap text-sm">.{{ baseDomain }}</span>
                        </div>
                        <Button class="mt-3 w-full" variant="secondary" :disabled="slug.trim() === ''">লগইন পাতায় যান</Button>
                    </form>
                </div>
            </section>
        </main>

        <footer class="border-t bg-card/60">
            <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-3 px-5 py-6 text-sm text-muted-foreground">
                <span>© {{ new Date().getFullYear() }} {{ appName }}</span>
                <span class="flex items-center gap-4"><a href="#features" class="hover:text-foreground">ফিচার</a><Link href="/register" class="hover:text-foreground">রেজিস্টার</Link><a href="#faq" class="hover:text-foreground">প্রশ্নোত্তর</a></span>
            </div>
        </footer>
    </div>
</template>
