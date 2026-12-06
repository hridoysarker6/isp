<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Row { id: number; code: string; name: string; status: string; phone: string | null; balance_minor: number; credit_limit_minor: number; customers: number }
defineProps<{ resellers: Row[] }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Resellers'), href: '/admin/resellers' }];
const money = (m: number) => `${m < 0 ? '−' : ''}৳${n(Math.trunc(Math.abs(m) / 100))}`;

const form = useForm({ name: '', phone: '', email: '', credit_limit_taka: '', low_balance_taka: '' });
const create = () => form.post(route('admin.resellers.store'), { onSuccess: () => form.reset() });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Resellers')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Add a reseller') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-2 md:grid-cols-6" @submit.prevent="create">
                        <Input v-model="form.name" :placeholder="t('Name')" class="md:col-span-2" required />
                        <Input v-model="form.phone" :placeholder="t('Phone')" />
                        <Input v-model="form.email" type="email" :placeholder="t('Email')" />
                        <Input v-model="form.credit_limit_taka" inputmode="decimal" :placeholder="t('Credit limit (৳)')" />
                        <Button size="sm" :disabled="form.processing">{{ t('Add') }}</Button>
                    </form>
                    <InputError :message="form.errors.name || form.errors.credit_limit_taka" />
                </CardContent>
            </Card>

            <Card>
                <CardContent class="p-0">
                    <p v-if="!resellers.length" class="p-4 text-sm text-muted-foreground">{{ t('No resellers yet.') }}</p>
                    <table v-else class="w-full text-sm">
                        <thead class="text-left text-muted-foreground"><tr class="border-b"><th class="p-3">{{ t('Reseller') }}</th><th>{{ t('Customers') }}</th><th class="text-right">{{ t('Wallet') }}</th><th class="text-right">{{ t('Credit limit') }}</th><th class="p-3">{{ t('Status') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="r in resellers" :key="r.id" class="border-b last:border-0">
                                <td class="p-3"><Link :href="route('admin.resellers.show', { reseller: r.id })" class="font-medium hover:underline">{{ r.name }}</Link> <span class="font-mono text-xs text-muted-foreground">{{ r.code }}</span></td>
                                <td>{{ n(r.customers) }}</td>
                                <td class="text-right font-mono" :class="r.balance_minor < 0 ? 'text-destructive' : ''">{{ money(r.balance_minor) }}</td>
                                <td class="text-right font-mono">{{ money(r.credit_limit_minor) }}</td>
                                <td class="p-3"><Badge :variant="r.status === 'active' ? 'secondary' : 'destructive'">{{ t(r.status) }}</Badge></td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
