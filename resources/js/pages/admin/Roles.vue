<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import StepUpCard from '@/components/StepUpCard.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface RoleRow { code: string; name: string; is_system: boolean; rank: number; parent: string | null; users: number; permissions: number }
interface Detail {
    code: string; name: string; is_system: boolean;
    modules: { module: string; items: { permission: string; grade: string | null; step_up: boolean }[] }[];
    limits: { key: string; value: number; unit: string }[];
}
const props = defineProps<{ roles: RoleRow[]; role: Detail | null }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Roles & rights'), href: '/admin/roles' }];
const editable = computed(() => props.role !== null && !props.role.is_system);
const sel = 'h-8 rounded-md border bg-background px-2 text-xs';

const clone = useForm({ from: props.role?.code ?? 'owner', code: '', name: '' });
const doClone = () => {
    clone.from = props.role?.code ?? clone.from;
    clone.post(route('admin.roles.clone'), { onSuccess: () => clone.reset('code', 'name') });
};
const setGrade = (permission: string, grade: string) =>
    router.put(route('admin.roles.permission', { role: props.role!.code }), { permission, grade }, { preserveScroll: true });
const setLimit = (key: string, value: number) =>
    router.put(route('admin.roles.limit', { role: props.role!.code }), { key, value }, { preserveScroll: true });
const limitLabels: Record<string, string> = {
    refund_minor: 'Refund without approval (taka)',
    promise_days: 'Promise to pay without approval (days)',
    discount_percent: 'Highest discount (%)',
    backdate_days: 'Backdate a payment (days)',
};
// Money is stored in poisha and typed in whole taka.
const shown = (key: string, v: number) => (key.endsWith('_minor') ? Math.trunc(v / 100) : v);
const saveLimit = (key: string, typed: string) => {
    const whole = Math.max(0, Math.trunc(Number(typed) || 0));
    setLimit(key, key.endsWith('_minor') ? whole * 100 : whole);
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Roles')" />
        <div class="grid gap-6 p-4 lg:grid-cols-[18rem_1fr]">
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Roles') }}</CardTitle></CardHeader>
                <CardContent class="space-y-1">
                    <Link v-for="r in roles" :key="r.code" :href="route('admin.roles', { role: r.code })" class="flex items-center justify-between rounded-md px-2 py-1.5 text-sm hover:bg-muted" :class="role?.code === r.code ? 'bg-muted font-medium' : ''">
                        <span>{{ t(r.name) }}<Badge v-if="!r.is_system" variant="outline" class="ml-2">{{ t('custom') }}</Badge></span>
                        <span class="text-xs text-muted-foreground">{{ n(r.users) }} {{ t('users') }}</span>
                    </Link>
                </CardContent>
            </Card>

            <div v-if="role" class="space-y-6">
                <StepUpCard />
                <InputError :message="errors.user || errors.role" />
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t(role.name) }}</CardTitle></CardHeader>
                    <CardContent class="space-y-3">
                        <p v-if="role.is_system" class="text-sm text-muted-foreground">{{ t('The rights of a system role are fixed; only its limits can be changed. Copy one to make your own rights.') }}</p>
                        <form class="flex flex-wrap items-end gap-2" @submit.prevent="doClone">
                            <Input v-model="clone.code" class="w-40" placeholder="code (a-z, 0-9, _)" /><Input v-model="clone.name" class="w-56" :placeholder="t('Name')" />
                            <Button size="sm" variant="outline" :disabled="clone.processing">{{ t('Copy this role') }}</Button>
                        </form>
                        <InputError :message="clone.errors.code || clone.errors.name" />
                    </CardContent>
                </Card>

                <Card v-if="role.limits.length">
                    <CardHeader><CardTitle class="text-base">{{ t('Limits') }}</CardTitle></CardHeader>
                    <CardContent class="space-y-2">
                        <div v-for="l in role.limits" :key="l.key" class="flex items-center justify-between gap-2 text-sm">
                            <span>{{ t(limitLabels[l.key] ?? l.key) }}</span>
                            <Input class="h-8 w-32" :model-value="shown(l.key, l.value)" type="number" min="0" step="1" @change="saveLimit(l.key, ($event.target as HTMLInputElement).value)" />
                        </div>
                        <p class="text-xs text-muted-foreground">{{ t('Above the limit, the request goes to the Approvals page for someone with a higher limit.') }}</p>
                    </CardContent>
                </Card>

                <Card v-for="m in role.modules" :key="m.module">
                    <CardHeader><CardTitle class="text-sm uppercase text-muted-foreground">{{ m.module }}</CardTitle></CardHeader>
                    <CardContent class="space-y-1">
                        <div v-for="i in m.items" :key="i.permission" class="flex items-center justify-between gap-2 text-sm">
                            <span>{{ i.permission }}<Badge v-if="i.step_up" variant="outline" class="ml-2">{{ t('re-verify') }}</Badge></span>
                            <select v-if="editable" :class="sel" :value="i.grade ?? ''" @change="setGrade(i.permission, ($event.target as HTMLSelectElement).value)">
                                <option value="">—</option><option value="view">{{ t('view') }}</option><option value="limited">{{ t('limited') }}</option><option value="full">{{ t('full') }}</option>
                            </select>
                            <Badge v-else :variant="i.grade ? 'secondary' : 'outline'">{{ i.grade ?? '—' }}</Badge>
                        </div>
                    </CardContent>
                </Card>
            </div>
            <p v-else class="text-sm text-muted-foreground">{{ t('Role not found.') }}</p>
        </div>
    </AppLayout>
</template>
