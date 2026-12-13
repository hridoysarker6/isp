<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Settlement { id: number; submitted_minor: number; difference_minor: number; status: string; submitted_at: string }
const props = defineProps<{
    collector: { user_id: number; name: string; contact: string; status: string; cash_limit_minor: number }; cash_minor: number;
    customers: { id: number; code: string; name: string; route: string | null }[]; settlements: Settlement[];
}>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Collectors'), href: '/admin/collectors' }, { title: props.collector.name, href: '#' }];
const money = (m: number) => `${m < 0 ? '−' : ''}৳${n(Math.trunc(Math.abs(m) / 100))}`;

const settings = useForm({ cash_limit_taka: props.collector.cash_limit_minor ? String(Math.trunc(props.collector.cash_limit_minor / 100)) : '', status: props.collector.status });
const save = () => settings.patch(route('admin.collectors.update', { user: props.collector.user_id }), { preserveScroll: true });
const assign = useForm({ codes: '', route: '' });
const doAssign = () => assign.post(route('admin.collectors.assign', { user: props.collector.user_id }), { preserveScroll: true, onSuccess: () => assign.reset('codes') });
const release = (id: number) => router.delete(route('admin.collectors.release', { user: props.collector.user_id, customer: id }), { preserveScroll: true });
</script>

<template>
    <Head :title="collector.name" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto w-full max-w-4xl space-y-4 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />
            <Card>
                <CardHeader><CardTitle class="flex items-center gap-2 text-base">{{ collector.name }} <span class="text-xs font-normal text-muted-foreground">{{ collector.contact }}</span><Badge :variant="collector.status === 'active' ? 'secondary' : 'destructive'">{{ t(collector.status) }}</Badge></CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <p class="text-sm">{{ t('Cash held') }}: <span class="font-mono text-lg font-bold">{{ money(cash_minor) }}</span></p>
                    <form class="flex flex-wrap items-center gap-2" @submit.prevent="save">
                        <Input v-model="settings.cash_limit_taka" inputmode="decimal" :placeholder="t('Cash limit (৳)')" class="w-40" />
                        <select v-model="settings.status" class="rounded-md border bg-background px-2 py-2 text-sm"><option value="active">{{ t('active') }}</option><option value="suspended">{{ t('suspended') }}</option></select>
                        <Button size="sm" :disabled="settings.processing">{{ t('Save') }}</Button>
                    </form>
                    <InputError :message="settings.errors.cash_limit_taka || settings.errors.status" />
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Customers on this collector\'s list') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <form class="grid gap-2 sm:grid-cols-3" @submit.prevent="doAssign">
                        <Input v-model="assign.codes" :placeholder="t('Customer codes, e.g. C000001 C000002')" class="sm:col-span-2" />
                        <Input v-model="assign.route" :placeholder="t('Route / area (optional)')" />
                        <Button size="sm" class="sm:col-span-3" :disabled="assign.processing">{{ t('Add to the list') }}</Button>
                    </form>
                    <InputError :message="assign.errors.codes" />
                    <p v-if="!customers.length" class="text-sm text-muted-foreground">{{ t('No customers yet.') }}</p>
                    <ul v-else class="divide-y text-sm">
                        <li v-for="c in customers" :key="c.id" class="flex items-center justify-between py-1.5"><span>{{ c.name }} <span class="font-mono text-xs text-muted-foreground">{{ c.code }}<template v-if="c.route"> · {{ c.route }}</template></span></span><Button size="sm" variant="outline" @click="release(c.id)">{{ t('Remove') }}</Button></li>
                    </ul>
                </CardContent>
            </Card>

            <Card v-if="settlements.length">
                <CardHeader><CardTitle class="text-base">{{ t('Hand-overs') }}</CardTitle></CardHeader>
                <CardContent><ul class="divide-y text-sm"><li v-for="s in settlements" :key="s.id" class="flex justify-between py-1.5"><span class="font-mono">{{ money(s.submitted_minor) }}<span v-if="s.difference_minor !== 0" class="ml-1 text-xs text-amber-600">({{ money(s.difference_minor) }})</span> <span class="text-xs text-muted-foreground">{{ s.submitted_at }}</span></span><Badge :variant="s.status === 'approved' ? 'secondary' : s.status === 'disputed' ? 'destructive' : 'default'">{{ t(s.status) }}</Badge></li></ul></CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
