<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Member { id: number; name: string; email: string; role: string; status: string; last_login_at: string | null; is_me: boolean }
defineProps<{ staff: Member[]; roles: { value: string; can: string[] }[] }>();

const blurb: Record<string, string> = {
    owner: 'Everything, including staff and plans',
    support: 'Look at ISPs and open them read-only',
    billing: 'Record payments, change plans and subscriptions',
    devops: 'Look at ISPs only',
};
const page = usePage();
const problem = computed(() => (page.props.errors as Record<string, string>).role);
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';

const add = useForm({ name: '', email: '', role: 'support', password: '' });
const create = () => add.post('/staff', { preserveScroll: true, onSuccess: () => add.reset() });

// one row opens at a time, either to change the person or to set a new password
const open = ref<number | null>(null);
const mode = ref<'edit' | 'password'>('edit');
const edit = useForm({ name: '', role: '', status: '' });
const reset = useForm({ password: '' });
const begin = (m: Member, how: 'edit' | 'password') => {
    open.value = m.id;
    mode.value = how;
    edit.defaults({ name: m.name, role: m.role, status: m.status }).reset();
    edit.clearErrors();
    reset.reset();
    reset.clearErrors();
};
const save = (m: Member) => edit.put(`/staff/${m.id}`, { preserveScroll: true, onSuccess: () => (open.value = null) });
const setPassword = (m: Member) => reset.put(`/staff/${m.id}/password`, { preserveScroll: true, onSuccess: () => { open.value = null; reset.reset(); } });
const toggle = (m: Member) => {
    const next = m.status === 'active' ? 'disabled' : 'active';
    if (next === 'disabled' && !window.confirm(`Switch off ${m.name}? They are signed out at once and cannot sign in again until you switch them back on.`)) return;
    router.put(`/staff/${m.id}`, { name: m.name, role: m.role, status: next }, { preserveScroll: true });
};
</script>

<template>
    <Head title="Staff" />
    <CentralLayout>
        <Card>
            <CardHeader><CardTitle class="text-base">Platform staff</CardTitle></CardHeader>
            <CardContent class="space-y-3">
                <p class="max-w-3xl text-sm text-muted-foreground">People who can sign in to this admin. Nobody is deleted, because the audit log points at them: a person who leaves is switched off.</p>
                <InputError :message="problem" />
                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground"><tr><th class="py-1">Name</th><th>Role</th><th>Status</th><th>Last sign-in</th><th></th></tr></thead>
                    <tbody>
                        <template v-for="m in staff" :key="m.id">
                            <tr class="border-t">
                                <td class="py-1.5"><span class="font-medium">{{ m.name }}</span> <Badge v-if="m.is_me" variant="secondary">you</Badge><div class="text-xs text-muted-foreground">{{ m.email }}</div></td>
                                <td class="capitalize">{{ m.role }}</td>
                                <td><Badge :variant="m.status === 'active' ? 'default' : 'secondary'">{{ m.status === 'active' ? 'Active' : 'Switched off' }}</Badge></td>
                                <td class="text-muted-foreground">{{ m.last_login_at ?? 'never' }}</td>
                                <td class="space-x-1 text-right">
                                    <Button size="sm" variant="outline" @click="begin(m, 'edit')">Edit</Button>
                                    <Button size="sm" variant="outline" @click="begin(m, 'password')">New password</Button>
                                    <Button v-if="!m.is_me" size="sm" variant="outline" @click="toggle(m)">{{ m.status === 'active' ? 'Switch off' : 'Switch on' }}</Button>
                                </td>
                            </tr>
                            <tr v-if="open === m.id" class="bg-muted/40">
                                <td colspan="5" class="p-3">
                                    <form v-if="mode === 'edit'" class="flex flex-wrap items-end gap-3" @submit.prevent="save(m)">
                                        <div class="grid gap-1"><Label :for="`n${m.id}`">Name</Label><Input :id="`n${m.id}`" v-model="edit.name" class="w-56" /><InputError :message="edit.errors.name" /></div>
                                        <div class="grid gap-1"><Label :for="`r${m.id}`">Role</Label><select :id="`r${m.id}`" v-model="edit.role" :class="sel" :disabled="m.is_me"><option v-for="r in roles" :key="r.value" :value="r.value">{{ r.value }}</option></select></div>
                                        <Button :disabled="edit.processing">Save</Button><Button type="button" variant="ghost" @click="open = null">Cancel</Button>
                                    </form>
                                    <form v-else class="flex flex-wrap items-end gap-3" @submit.prevent="setPassword(m)">
                                        <div class="grid gap-1"><Label :for="`p${m.id}`">New password for {{ m.name }}</Label><Input :id="`p${m.id}`" v-model="reset.password" type="password" autocomplete="new-password" class="w-72" /><InputError :message="reset.errors.password" /></div>
                                        <Button :disabled="reset.processing">Set password</Button><Button type="button" variant="ghost" @click="open = null">Cancel</Button>
                                        <p class="w-full text-xs text-muted-foreground">At least 12 characters. Tell them in person or by phone; they can change it under "Password &amp; profile".</p>
                                    </form>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </CardContent>
        </Card>

        <Card>
            <CardHeader><CardTitle class="text-base">Add a person</CardTitle></CardHeader>
            <CardContent>
                <form class="grid max-w-2xl gap-3 md:grid-cols-2" @submit.prevent="create">
                    <div class="grid gap-1"><Label for="name">Name</Label><Input id="name" v-model="add.name" /><InputError :message="add.errors.name" /></div>
                    <div class="grid gap-1"><Label for="email">Email</Label><Input id="email" v-model="add.email" type="email" autocomplete="off" /><InputError :message="add.errors.email" /></div>
                    <div class="grid gap-1"><Label for="role">Role</Label><select id="role" v-model="add.role" :class="sel"><option v-for="r in roles" :key="r.value" :value="r.value">{{ r.value }}</option></select><p class="text-xs text-muted-foreground">{{ blurb[add.role] }}</p></div>
                    <div class="grid gap-1"><Label for="pw">First password</Label><Input id="pw" v-model="add.password" type="password" autocomplete="new-password" /><InputError :message="add.errors.password" /></div>
                    <div class="md:col-span-2"><Button :disabled="add.processing">Add person</Button></div>
                </form>
            </CardContent>
        </Card>
    </CentralLayout>
</template>
