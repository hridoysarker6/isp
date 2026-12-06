<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Head, useForm } from '@inertiajs/vue3';

const form = useForm({ email: '', password: '' });
const submit = () => form.post('/login', { onFinish: () => form.reset('password') });
</script>

<template>
    <Head title="Platform sign-in" />
    <div class="flex min-h-screen items-center justify-center bg-background p-6">
        <Card class="w-full max-w-sm">
            <CardHeader><CardTitle>Platform admin</CardTitle></CardHeader>
            <CardContent>
                <form class="grid gap-4" @submit.prevent="submit">
                    <div class="grid gap-1">
                        <Label for="email">Email</Label>
                        <Input id="email" v-model="form.email" type="email" autocomplete="email" required autofocus />
                        <InputError :message="form.errors.email" />
                    </div>
                    <div class="grid gap-1">
                        <Label for="password">Password</Label>
                        <Input id="password" v-model="form.password" type="password" autocomplete="current-password" required />
                    </div>
                    <Button :disabled="form.processing">Sign in</Button>
                </form>
            </CardContent>
        </Card>
    </div>
</template>
