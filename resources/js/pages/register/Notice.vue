<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Head } from '@inertiajs/vue3';

defineProps<{ kind: 'sent' | 'verified' | 'invalid' }>();
</script>

<template>
    <Head title="ISP রেজিস্ট্রেশন" />
    <div class="flex min-h-screen items-center justify-center bg-background p-6">
        <Card class="w-full max-w-md">
            <CardHeader>
                <CardTitle v-if="kind === 'sent'">ইমেইল দেখুন</CardTitle>
                <CardTitle v-else-if="kind === 'verified'">ইমেইল নিশ্চিত হয়েছে</CardTitle>
                <CardTitle v-else>লিংকটি কাজ করছে না</CardTitle>
            </CardHeader>
            <CardContent class="space-y-3 text-sm">
                <template v-if="kind === 'sent'">
                    <p>আপনার আবেদন পেয়েছি। ইমেইলে একটি নিশ্চিতকরণ লিংক পাঠানো হয়েছে, সেটিতে ক্লিক করুন (স্প্যাম ফোল্ডারও দেখুন)।</p>
                    <p class="text-muted-foreground">লিংক ৩ দিন বৈধ।</p>
                </template>
                <template v-else-if="kind === 'verified'">
                    <p>ধন্যবাদ! আপনার আবেদন এখন আমাদের টিমের যাচাইয়ের অপেক্ষায়।</p>
                    <p class="text-muted-foreground">অনুমোদন হলে ইমেইলে লগইন লিংক পাঠানো হবে।</p>
                </template>
                <template v-else>
                    <p>লিংকটি ভুল, মেয়াদ শেষ অথবা আগেই ব্যবহার হয়েছে। প্রয়োজনে আবার আবেদন করুন।</p>
                    <a href="/register" class="underline">নতুন আবেদন</a>
                </template>
            </CardContent>
        </Card>
    </div>
</template>
