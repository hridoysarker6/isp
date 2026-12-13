<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Row { user_id: number; name: string; contact: string; status: string; cash_limit_minor: number; cash_minor: number; customers: number }
interface Settlement { id: number; user_name: string; expected_minor: number; submitted_minor: number; difference_minor: number; note: string | null; submitted_at: string }
const props = defineProps<{ collectors: Row[]; settlements: Settlement[]; candidates: { id: number; name: string; contact: string }[]; accounts: { id: number; code: string; name: string }[] }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Collectors'), href: '/admin/collectors' }];
const money = (m: number) => `${m < 0 ? '−' : ''}৳${n(Math.trunc(Math.abs(m) / 100))}`;

const form = useForm({ user_id: props.candidates[0]?.id ?? '', cash_limit_taka: '' });
const enrol = () => form.post(route('admin.collectors.enrol'), { onSuccess: () => form.reset('cash_limit_taka') });
const into = ref<number | string>(props.accounts[0]?.id ?? '');
const approve = (id: number) => router.post(route('admin.settlements.approve', { settlement: id }), { money_account_id: into.value }, { preserveScroll: true });
const dispute = (id: number) => {
    const reason = window.prompt(t('Why is this being disputed?'));
    if (reason) router.post(route('admin.settlements.dispute', { settlement: id }), { reason }, { preserveScroll: true });
};
</script>

<template>
    <Head :title="t('Collectors')" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto w-full max-w-4xl space-y-4 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />

            <Card v-if="settlements.length">
                <CardHeader><CardTitle class="text-base">{{ t('Cash handed over, waiting for you') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <label class="flex items-center gap-2 text-sm">{{ t('Money went into') }}
                        <select v-model="into" class="rounded-md border bg-background px-2 py-1"><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.code }} · {{ a.name }}</option></select>
                    </label>
                    <ul class="divide-y text-sm">
                        <li v-for="s in settlements" :key="s.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <span><strong>{{ s.user_name }}</strong> · <span class="font-mono">{{ money(s.submitted_minor) }}</span>
                                <span v-if="s.difference_minor !== 0" class="ml-1 text-xs text-amber-600">({{ t('holds') }} {{ money(s.expected_minor) }}, {{ t('short') }} {{ money(-s.difference_minor) }})</span>
                                <br /><span class="text-xs text-muted-foreground">{{ s.submitted_at }}<template v-if="s.note"> · {{ s.note }}</template></span></span>
                            <span class="flex gap-1"><Button size="sm" @click="approve(s.id)">{{ t('Cash received') }}</Button><Button size="sm" variant="outline" @click="dispute(s.id)">{{ t('Dispute') }}</Button></span>
                        </li>
                    </ul>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Collectors') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <p v-if="!collectors.length" class="text-sm text-muted-foreground">{{ t('No collectors yet.') }}</p>
                    <table v-else class="w-full text-sm">
                        <thead class="text-left text-muted-foreground"><tr class="border-b"><th class="py-1">{{ t('Name') }}</th><th class="text-right">{{ t('Cash held') }}</th><th class="text-right">{{ t('Limit') }}</th><th class="text-right">{{ t('Customers') }}</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="c in collectors" :key="c.user_id" class="border-b last:border-0">
                                <td class="py-2">{{ c.name }} <Badge v-if="c.status !== 'active'" variant="destructive">{{ t(c.status) }}</Badge><br /><span class="text-xs text-muted-foreground">{{ c.contact }}</span></td>
                                <td class="text-right font-mono">{{ money(c.cash_minor) }}</td>
                                <td class="text-right font-mono">{{ c.cash_limit_minor ? money(c.cash_limit_minor) : '—' }}</td>
                                <td class="text-right">{{ n(c.customers) }}</td>
                                <td class="text-right"><Link :href="route('admin.collectors.show', { user: c.user_id })" class="text-primary underline">{{ t('Open') }}</Link></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>

            <Card v-if="candidates.length">
                <CardHeader><CardTitle class="text-base">{{ t('Add a collector') }}</CardTitle></CardHeader>
                <CardContent>
                    <p class="mb-2 text-sm text-muted-foreground">{{ t('Staff with the Collector role who are not yet set up. The cash limit is how much they may hold before they must hand it over (empty = no limit).') }}</p>
                    <form class="flex flex-wrap gap-2" @submit.prevent="enrol">
                        <select v-model="form.user_id" class="rounded-md border bg-background px-2 text-sm"><option v-for="c in candidates" :key="c.id" :value="c.id">{{ c.name }} · {{ c.contact }}</option></select>
                        <Input v-model="form.cash_limit_taka" inputmode="decimal" :placeholder="t('Cash limit (৳)')" class="w-40" />
                        <Button size="sm" :disabled="form.processing">{{ t('Add') }}</Button>
                    </form>
                    <InputError :message="form.errors.user_id || form.errors.cash_limit_taka" />
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
