<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

interface Row {
    id: number; code: string; name: string; type: string; speed_down_kbps: number; speed_up_kbps: number;
    price_minor: number; validity_days: number | null; is_active: boolean; connections: number;
}
defineProps<{ packages: Row[]; types: string[] }>();

const { t, n } = useI18n();
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Packages'), href: '/admin/packages' }];
const taka = (minor: number) => `৳${n((minor / 100).toFixed(2).replace(/\.00$/, ''))}`;
const mbps = (kbps: number) => `${n(kbps / 1000)} Mbps`;

const form = useForm({ code: '', name: '', type: 'pppoe', speed_down_mbps: 10, speed_up_mbps: 10, price_taka: 500, validity_days: '' as number | '' });
const create = () => form.post(route('admin.packages.store'), { preserveScroll: true, onSuccess: () => form.reset('code', 'name') });

const priceFor = ref<number | null>(null);
const price = useForm({ price_taka: 0, effective_from: new Date().toISOString().slice(0, 10) });
const savePrice = (id: number) => price.put(route('admin.packages.price', { package: id }), { preserveScroll: true, onSuccess: () => (priceFor.value = null) });
const toggle = (p: Row) => router.patch(route('admin.packages.status', { package: p.id }), { active: !p.is_active }, { preserveScroll: true });
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Packages')" />
        <div class="space-y-6 p-4">
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Add package') }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="grid gap-4 md:grid-cols-4 lg:grid-cols-7" @submit.prevent="create">
                        <div class="grid gap-1"><Label>{{ t('Code') }}</Label><Input v-model="form.code" /><InputError :message="form.errors.code" /></div>
                        <div class="grid gap-1"><Label>{{ t('Name') }}</Label><Input v-model="form.name" /><InputError :message="form.errors.name" /></div>
                        <div class="grid gap-1"><Label>{{ t('Type') }}</Label><select v-model="form.type" :class="sel"><option v-for="x in types" :key="x" :value="x">{{ t(x) }}</option></select></div>
                        <div class="grid gap-1"><Label>{{ t('Download (Mbps)') }}</Label><Input v-model="form.speed_down_mbps" type="number" step="0.1" /><InputError :message="form.errors.speed_down_mbps" /></div>
                        <div class="grid gap-1"><Label>{{ t('Upload (Mbps)') }}</Label><Input v-model="form.speed_up_mbps" type="number" step="0.1" /></div>
                        <div class="grid gap-1"><Label>{{ t('Price (৳)') }}</Label><Input v-model="form.price_taka" type="number" step="1" /><InputError :message="form.errors.price_taka" /></div>
                        <div class="flex items-end"><Button :disabled="form.processing">{{ t('Create') }}</Button></div>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Packages') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <p v-if="!packages.length" class="text-sm text-muted-foreground">{{ t('No packages yet.') }}</p>
                    <div v-for="p in packages" :key="p.id" class="rounded-md border p-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <div class="font-medium">{{ p.name }} <span class="text-sm font-normal text-muted-foreground">{{ p.code }}</span></div>
                                <div class="mt-1 flex flex-wrap gap-1">
                                    <Badge variant="secondary">{{ t(String(p.type)) }}</Badge>
                                    <Badge variant="secondary">{{ mbps(p.speed_down_kbps) }} / {{ mbps(p.speed_up_kbps) }}</Badge>
                                    <Badge>{{ taka(p.price_minor) }}</Badge>
                                    <Badge variant="outline">{{ n(p.connections) }} {{ t('connections') }}</Badge>
                                    <Badge v-if="!p.is_active" variant="destructive">{{ t('Inactive') }}</Badge>
                                </div>
                            </div>
                            <div class="flex gap-2">
                                <Button size="sm" variant="outline" @click="priceFor = priceFor === p.id ? null : p.id; price.price_taka = p.price_minor / 100">{{ t('Change price') }}</Button>
                                <Button size="sm" variant="outline" @click="toggle(p)">{{ p.is_active ? t('Disable') : t('Enable') }}</Button>
                            </div>
                        </div>
                        <form v-if="priceFor === p.id" class="mt-3 flex flex-wrap items-end gap-2" @submit.prevent="savePrice(p.id)">
                            <div class="grid gap-1"><Label>{{ t('New price (৳)') }}</Label><Input v-model="price.price_taka" type="number" /></div>
                            <div class="grid gap-1"><Label>{{ t('From date') }}</Label><Input v-model="price.effective_from" type="date" /></div>
                            <Button size="sm" :disabled="price.processing">{{ t('Save') }}</Button>
                            <InputError :message="price.errors.price_taka || price.errors.effective_from" />
                        </form>
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
