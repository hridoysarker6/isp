<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

const props = defineProps<{ baseDomain: string }>();

const form = useForm({ isp_name: '', slug: '', owner_name: '', owner_phone: '', owner_email: '', password: '', password_confirmation: '', website: '' });

// Words for the problems the server reports about the subdomain / email.
const problems: Record<string, string> = {
    invalid: 'ইংরেজি ছোট হাতের অক্ষর, সংখ্যা ও হাইফেন (-) দিয়ে ৩–৩০ অক্ষরের নাম দিন; শুরুতে অক্ষর থাকতে হবে।',
    reserved: 'এই নামটি সংরক্ষিত, অন্য নাম দিন।',
    taken: 'এই নামটি আগেই নেওয়া হয়ে গেছে, অন্য নাম দিন।',
    email_in_use: 'এই ইমেইলে একটি আবেদন আগেই আছে। ইমেইল (স্প্যামসহ) দেখুন।',
};
const say = (code?: string) => (code === undefined ? undefined : (problems[code] ?? code));

const slugState = ref<'idle' | 'checking' | 'ok' | string>('idle');
let timer: ReturnType<typeof setTimeout> | undefined;
watch(
    () => form.slug,
    (v) => {
        const slug = v.trim().toLowerCase();
        clearTimeout(timer);
        if (slug === '') {
            slugState.value = 'idle';
            return;
        }
        slugState.value = 'checking';
        timer = setTimeout(async () => {
            try {
                const r = await fetch(`/register/slug?slug=${encodeURIComponent(slug)}`, { headers: { Accept: 'application/json' } });
                const j = (await r.json()) as { problem: string | null };
                if (form.slug.trim().toLowerCase() === slug) slugState.value = j.problem ?? 'ok';
            } catch {
                slugState.value = 'idle';
            }
        }, 350);
    },
);
const slugMessage = computed(() => (slugState.value === 'ok' || slugState.value === 'idle' || slugState.value === 'checking' ? undefined : say(slugState.value)));

const submit = () => form.post('/register', { onFinish: () => form.reset('password', 'password_confirmation') });
</script>

<template>
    <Head title="নতুন ISP রেজিস্ট্রেশন" />
    <div class="flex min-h-screen items-center justify-center bg-background p-6">
        <Card class="w-full max-w-lg">
            <CardHeader>
                <CardTitle>নতুন ISP রেজিস্ট্রেশন</CardTitle>
                <CardDescription>আবেদন জমা দিন। ইমেইল নিশ্চিত হলে আমাদের টিম যাচাই করে অনুমোদন করবে, তারপর আপনার ISP চালু হবে।</CardDescription>
            </CardHeader>
            <CardContent>
                <form class="grid gap-4" @submit.prevent="submit">
                    <div class="grid gap-1">
                        <Label for="isp_name">ISP-র নাম</Label>
                        <Input id="isp_name" v-model="form.isp_name" required autofocus />
                        <InputError :message="form.errors.isp_name" />
                    </div>
                    <div class="grid gap-1">
                        <Label for="slug">সাবডোমেইন</Label>
                        <div class="flex items-center gap-2">
                            <Input id="slug" v-model="form.slug" class="lowercase" autocapitalize="none" autocomplete="off" required placeholder="acme" />
                            <span class="whitespace-nowrap text-sm text-muted-foreground">.{{ props.baseDomain }}</span>
                        </div>
                        <p v-if="slugState === 'checking'" class="text-xs text-muted-foreground">যাচাই হচ্ছে…</p>
                        <p v-else-if="slugState === 'ok'" class="text-xs text-green-600">নামটি পাওয়া যাবে: {{ form.slug.trim().toLowerCase() }}.{{ props.baseDomain }}</p>
                        <InputError :message="slugMessage ?? say(form.errors.slug)" />
                    </div>
                    <div class="grid gap-1">
                        <Label for="owner_name">মালিকের নাম</Label>
                        <Input id="owner_name" v-model="form.owner_name" autocomplete="name" required />
                        <InputError :message="form.errors.owner_name" />
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-1">
                            <Label for="owner_phone">মোবাইল নম্বর</Label>
                            <Input id="owner_phone" v-model="form.owner_phone" inputmode="tel" autocomplete="tel" placeholder="01XXXXXXXXX" required />
                            <InputError :message="form.errors.owner_phone ? 'সঠিক বাংলাদেশি মোবাইল নম্বর দিন (01XXXXXXXXX)।' : undefined" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="owner_email">ইমেইল (লগইন)</Label>
                            <Input id="owner_email" v-model="form.owner_email" type="email" autocomplete="email" required />
                            <InputError :message="say(form.errors.owner_email)" />
                        </div>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-1">
                            <Label for="password">পাসওয়ার্ড (কমপক্ষে ১২ অক্ষর)</Label>
                            <Input id="password" v-model="form.password" type="password" autocomplete="new-password" required />
                            <InputError :message="form.errors.password" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="password_confirmation">পাসওয়ার্ড আবার</Label>
                            <Input id="password_confirmation" v-model="form.password_confirmation" type="password" autocomplete="new-password" required />
                        </div>
                    </div>
                    <!-- Honeypot: hidden from people, bots fill it. -->
                    <input v-model="form.website" type="text" name="website" tabindex="-1" autocomplete="off" class="absolute -left-[9999px] h-0 w-0 opacity-0" aria-hidden="true" />
                    <Button :disabled="form.processing || (slugState !== 'ok' && slugState !== 'idle' && slugState !== 'checking')">আবেদন জমা দিন</Button>
                </form>
            </CardContent>
        </Card>
    </div>
</template>
