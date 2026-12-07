<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';

const props = defineProps<{ me: { name: string; email: string; role: string; last_login_at: string | null } }>();

const profile = useForm({ name: props.me.name });
const pw = useForm({ current_password: '', password: '', password_confirmation: '' });
const savePassword = () => pw.put('/account/password', { preserveScroll: true, onSuccess: () => pw.reset() });
</script>

<template>
    <Head title="Password & profile" />
    <CentralLayout>
        <Card>
            <CardHeader><CardTitle class="text-base">Profile</CardTitle></CardHeader>
            <CardContent>
                <p class="mb-3 text-sm text-muted-foreground">{{ me.email }} · role: <span class="capitalize">{{ me.role }}</span><span v-if="me.last_login_at"> · last sign-in {{ me.last_login_at }}</span></p>
                <form class="flex max-w-md items-end gap-2" @submit.prevent="profile.put('/account', { preserveScroll: true })">
                    <div class="grid flex-1 gap-1"><Label for="name">Name</Label><Input id="name" v-model="profile.name" /><InputError :message="profile.errors.name" /></div>
                    <Button :disabled="profile.processing || profile.name === me.name">Save</Button>
                </form>
                <p v-if="profile.recentlySuccessful" class="mt-2 text-sm text-green-600">Saved.</p>
            </CardContent>
        </Card>

        <Card>
            <CardHeader><CardTitle class="text-base">Change password</CardTitle></CardHeader>
            <CardContent>
                <form class="grid max-w-md gap-3" @submit.prevent="savePassword">
                    <div class="grid gap-1"><Label for="current">Current password</Label><Input id="current" v-model="pw.current_password" type="password" autocomplete="current-password" /><InputError :message="pw.errors.current_password" /></div>
                    <div class="grid gap-1"><Label for="new">New password</Label><Input id="new" v-model="pw.password" type="password" autocomplete="new-password" /><InputError :message="pw.errors.password" /><p class="text-xs text-muted-foreground">At least 12 characters.</p></div>
                    <div class="grid gap-1"><Label for="confirm">Repeat the new password</Label><Input id="confirm" v-model="pw.password_confirmation" type="password" autocomplete="new-password" /></div>
                    <div class="flex items-center gap-3"><Button :disabled="pw.processing">Change password</Button><span v-if="pw.recentlySuccessful" class="text-sm text-green-600">Password changed.</span></div>
                </form>
            </CardContent>
        </Card>
    </CentralLayout>
</template>
