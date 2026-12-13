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
    email: string | null;
    phone: string | null;
    status: string;
    last_login_at: string | null;
    roles: { code: string; name: string; scopes: string[] }[];
}
interface Named { id: number; name: string }
defineProps<{ users: Row[]; options: { roles: { code: string; name: string }[]; branches: Named[]; zones: Named[]; pops: Named[] } }>();

const { t } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Staff'), href: '/admin/users' }];

const form = useForm({ name: '', phone: '', email: '', role: 'support', password: '' });
const create = () => form.post(route('admin.users.store'), { preserveScroll: true, onSuccess: () => form.reset() });

const confirm = useForm({ current_password: '' });
const confirmPassword = () => confirm.post(route('step-up'), { preserveScroll: true, onSuccess: () => confirm.reset() });

const toggle = (u: Row) => router.patch(route('admin.users.status', { user: u.id }), { active: u.status !== 'active' }, { preserveScroll: true });

const rolesFor = ref<number | null>(null);
const grant = useForm({ role: 'support', scope_type: 'all', scope_id: '' as number | '' });
const doGrant = (id: number) =>
    grant.post(route('admin.users.roles.assign', { user: id }), { preserveScroll: true, onSuccess: () => grant.reset('scope_id') });
const revoke = (id: number, role: string) => router.delete(route('admin.users.roles.revoke', { user: id, role }), { preserveScroll: true });
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';

const phoneFor = ref<number | null>(null);
const phoneForm = useForm({ phone: '' });
const openPhone = (u: Row) => {
    phoneFor.value = phoneFor.value === u.id ? null : u.id;
    phoneForm.phone = u.phone ?? '';
    phoneForm.clearErrors();
};
const savePhone = (id: number) => phoneForm.put(route('admin.users.phone', { user: id }), { preserveScroll: true, onSuccess: () => (phoneFor.value = null) });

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
        <Head :title="t('Staff')" />
        <div class="space-y-6 p-4">
            <Card v-if="errors.step_up">
                <CardHeader><CardTitle class="text-base">{{ t('Confirm your password') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="flex max-w-md gap-2" @submit.prevent="confirmPassword">
                        <Input v-model="confirm.current_password" type="password" placeholder="Your password" autocomplete="current-password" />
                        <Button :disabled="confirm.processing">{{ t('Confirm') }}</Button>
                    </form>
                    <InputError :message="confirm.errors.current_password" />
                    <p class="mt-2 text-sm text-muted-foreground">{{ errors.step_up }} {{ t('Then repeat the action.') }}</p>
                </CardContent>
            </Card>

            <InputError :message="errors.user" />

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Add staff') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-3 lg:grid-cols-6" @submit.prevent="create">
                        <div class="grid gap-1">
                            <Label for="name">{{ t('Name') }}</Label><Input id="name" v-model="form.name" /><InputError :message="form.errors.name" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="phone">{{ t('Mobile number') }}</Label><Input id="phone" v-model="form.phone" type="tel" placeholder="01712345678" required /><InputError :message="form.errors.phone" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="email">{{ t('Email address (optional)') }}</Label><Input id="email" v-model="form.email" type="email" /><InputError :message="form.errors.email" />
                        </div>
                        <div class="grid gap-1">
                            <Label for="role">{{ t('Role') }}</Label>
                            <select id="role" v-model="form.role" class="h-9 rounded-md border bg-background px-2 text-sm">
                                <option v-for="r in options.roles" :key="r.code" :value="r.code">{{ t(r.name) }}</option>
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
                                <div class="font-medium">{{ u.name }} <span class="text-sm font-normal text-muted-foreground">{{ u.phone || t('No mobile number') }}<template v-if="u.email"> · {{ u.email }}</template></span></div>
                                <div class="mt-1 flex flex-wrap gap-1">
                                    <Badge v-for="r in u.roles" :key="r.code" variant="secondary">
                                        {{ t(r.name) }}<span v-if="r.scopes.some((s) => s !== 'all')" class="ml-1 opacity-70">({{ r.scopes.join(', ') }})</span>
                                    </Badge>
                                    <Badge :variant="u.status === 'active' ? 'default' : 'destructive'">{{ t(String(u.status)) }}</Badge>
                                </div>
                            </div>
                            <div class="flex gap-2">
                                <Button size="sm" variant="outline" @click="rolesFor = rolesFor === u.id ? null : u.id">{{ t('Roles') }}</Button>
                                <Button size="sm" variant="outline" @click="openPhone(u)">{{ t('Set mobile number') }}</Button>
                                <Button size="sm" variant="outline" @click="resetFor = resetFor === u.id ? null : u.id">{{ t('Reset password') }}</Button>
                                <Button size="sm" variant="outline" @click="toggle(u)">{{ u.status === 'active' ? t('Disable') : t('Enable') }}</Button>
                            </div>
                        </div>
                        <div v-if="rolesFor === u.id" class="mt-3 space-y-3 border-t pt-3">
                            <div v-for="r in u.roles" :key="r.code" class="flex items-center gap-2 text-sm">
                                <span class="w-40">{{ t(r.name) }}</span><span class="text-muted-foreground">{{ r.scopes.join(', ') }}</span>
                                <Button size="sm" variant="ghost" class="ml-auto" @click="revoke(u.id, r.code)">{{ t('Remove') }}</Button>
                            </div>
                            <form class="flex flex-wrap items-end gap-2" @submit.prevent="doGrant(u.id)">
                                <select v-model="grant.role" :class="sel"><option v-for="r in options.roles" :key="r.code" :value="r.code">{{ t(r.name) }}</option></select>
                                <select v-model="grant.scope_type" :class="sel" @change="grant.scope_id = ''">
                                    <option value="all">{{ t('Everywhere') }}</option><option value="branch">{{ t('One branch') }}</option>
                                    <option value="zone">{{ t('One area') }}</option><option value="pop">{{ t('One POP') }}</option>
                                </select>
                                <select v-if="grant.scope_type !== 'all'" v-model="grant.scope_id" :class="sel">
                                    <option value="">—</option>
                                    <option v-for="x in grant.scope_type === 'branch' ? options.branches : grant.scope_type === 'zone' ? options.zones : options.pops" :key="x.id" :value="x.id">{{ x.name }}</option>
                                </select>
                                <Button size="sm" :disabled="grant.processing">{{ t('Add role') }}</Button>
                            </form>
                            <InputError :message="grant.errors.role || grant.errors.scope_id" />
                        </div>
                        <form v-if="phoneFor === u.id" class="mt-3 flex max-w-md gap-2" @submit.prevent="savePhone(u.id)">
                            <Input v-model="phoneForm.phone" type="tel" placeholder="01712345678" />
                            <Button size="sm" :disabled="phoneForm.processing">{{ t('Save') }}</Button>
                        </form>
                        <InputError v-if="phoneFor === u.id" :message="phoneForm.errors.phone" />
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
