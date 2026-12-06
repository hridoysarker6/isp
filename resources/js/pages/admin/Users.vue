<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { useI18n } from '@/lib/i18n';
import { computed, ref } from 'vue';

interface Row {
    id: number;
    name: string;
    email: string;
    status: string;
    last_login_at: string | null;
    roles: { code: string; name: string }[];
}
defineProps<{ users: Row[]; roles: { code: string; name: string }[] }>();

const { t } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Staff'), href: '/admin/users' }];

const form = useForm({ name: '', email: '', role: 'support', password: '' });
const create = () => form.post(route('admin.users.store'), { preserveScroll: true, onSuccess: () => form.reset() });

const confirm = useForm({ current_password: '' });
const confirmPassword = () => confirm.post(route('step-up'), { preserveScroll: true, onSuccess: () => confirm.reset() });

const toggle = (u: Row) => router.patch(route('admin.users.status', { user: u.id }), { active: u.status !== 'active' }, { preserveScroll: true });

const resetFor = ref<number | null>(null);
const reset = useForm({ password: '' });
const doReset = (id: number) =>
    reset.put(route('admin.users.password', { user: id }), {
        preserveScroll: true,
        onSuccess: () => {
            reset.reset();
            resetFor.value = null;
        },
    });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Staff" />
        <div class="space-y-6 p-4">
            <Card v-if="errors.step_up">
                <CardHeader><CardTitle class="text-base">{{ t('Confirm your password') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="flex max-w-md gap-2" @submit.prevent="confirmPassword">
                        <Input v-model="confirm.current_password" type="password" placeholder="Your password" autocomplete="current-password" />
                        <Button :disabled="confirm.processing">{{ t('Confirm') }}</Button>
                    </form>
                    <InputError :message="confirm.errors.current_password" />
                    <p class="mt-2 text-sm text-muted-foreground">{{ errors.step_up }} Then repeat the action.</p>
                </CardContent>
            </Card>

            <InputError :message="errors.user" />

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Add staff') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-5" @submit.prevent="create">
                        <div class="grid gap-1">
                            <Label for="name">{{ t('Name') }}</Label><Input id="name" v-model="form.name" /><InputError :message="form.errors.name" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="email">{{ t('Email') }}</Label><Input id="email" v-model="form.email" type="email" /><InputError :message="form.errors.email" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="role">{{ t('Role') }}</Label>
                            <select id="role" v-model="form.role" class="h-9 rounded-md border bg-background px-2 text-sm">
                                <option v-for="r in roles" :key="r.code" :value="r.code">{{ r.name }}</option>
                            </select>
                            <InputError :message="form.errors.role" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="pw">{{ t('Temporary password') }}</Label><Input id="pw" v-model="form.password" type="text" /><InputError :message="form.errors.password" />
                        </div>
                        <div class="flex items-end"><Button :disabled="form.processing">{{ t('Create') }}</Button></div>
                    </form>
                    <p class="mt-2 text-xs text-muted-foreground">{{ t('The person must change this password at first sign-in.') }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Staff accounts') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <div v-for="u in users" :key="u.id" class="rounded-md border p-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <div class="font-medium">{{ u.name }} <span class="text-sm font-normal text-muted-foreground">{{ u.email }}</span></div>
                                <div class="mt-1 flex flex-wrap gap-1">
                                    <Badge v-for="r in u.roles" :key="r.code" variant="secondary">{{ r.name }}</Badge>
                                    <Badge :variant="u.status === 'active' ? 'default' : 'destructive'">{{ u.status }}</Badge>
                                </div>
                            </div>
                            <div class="flex gap-2">
                                <Button size="sm" variant="outline" @click="resetFor = resetFor === u.id ? null : u.id">{{ t('Reset password') }}</Button>
                                <Button size="sm" variant="outline" @click="toggle(u)">{{ u.status === 'active' ? t('Disable') : t('Enable') }}</Button>
                            </div>
                        </div>
                        <form v-if="resetFor === u.id" class="mt-3 flex max-w-md gap-2" @submit.prevent="doReset(u.id)">
                            <Input v-model="reset.password" placeholder="New temporary password" />
                            <Button size="sm" :disabled="reset.processing">{{ t('Save') }}</Button>
                        </form>
                        <InputError v-if="resetFor === u.id" :message="reset.errors.password" />
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
