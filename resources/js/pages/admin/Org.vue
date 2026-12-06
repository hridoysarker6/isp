<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Pop { id: number; name: string; address: string | null }
interface Zone { id: number; code: string; name: string; pops: Pop[] }
interface Branch { id: number; code: string; name: string; address: string | null; zones: Zone[] }
const props = defineProps<{ tree: Branch[] }>();

const { t } = useI18n();
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Branches & areas'), href: '/admin/org' }];
const zones = computed(() => props.tree.flatMap((b) => b.zones.map((z) => ({ id: z.id, label: `${b.name} / ${z.name}` }))));

const branch = useForm({ code: '', name: '', address: '' });
const zone = useForm({ branch_id: '' as number | '', code: '', name: '' });
const pop = useForm({ zone_id: '' as number | '', name: '', address: '' });
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Branches & areas')" />
        <div class="space-y-6 p-4">
            <div class="grid gap-4 lg:grid-cols-3">
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Add branch') }}</CardTitle></CardHeader>
                    <CardContent>
                        <form class="grid gap-3" @submit.prevent="branch.post(route('admin.org.branch'), { preserveScroll: true, onSuccess: () => branch.reset() })">
                            <div class="grid gap-1"><Label>{{ t('Code') }}</Label><Input v-model="branch.code" /><InputError :message="branch.errors.code" /></div>
                            <div class="grid gap-1"><Label>{{ t('Name') }}</Label><Input v-model="branch.name" /><InputError :message="branch.errors.name" /></div>
                            <div class="grid gap-1"><Label>{{ t('Address') }}</Label><Input v-model="branch.address" /></div>
                            <Button :disabled="branch.processing">{{ t('Create') }}</Button>
                        </form>
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Add zone') }}</CardTitle></CardHeader>
                    <CardContent>
                        <form class="grid gap-3" @submit.prevent="zone.post(route('admin.org.zone'), { preserveScroll: true, onSuccess: () => zone.reset() })">
                            <div class="grid gap-1">
                                <Label>{{ t('Branch') }}</Label>
                                <select v-model="zone.branch_id" :class="sel"><option value="" disabled>—</option><option v-for="b in tree" :key="b.id" :value="b.id">{{ b.name }}</option></select>
                                <InputError :message="zone.errors.branch_id" />
                            </div>
                            <div class="grid gap-1"><Label>{{ t('Code') }}</Label><Input v-model="zone.code" /><InputError :message="zone.errors.code" /></div>
                            <div class="grid gap-1"><Label>{{ t('Name') }}</Label><Input v-model="zone.name" /></div>
                            <Button :disabled="zone.processing">{{ t('Create') }}</Button>
                        </form>
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader><CardTitle class="text-base">{{ t('Add POP') }}</CardTitle></CardHeader>
                    <CardContent>
                        <form class="grid gap-3" @submit.prevent="pop.post(route('admin.org.pop'), { preserveScroll: true, onSuccess: () => pop.reset() })">
                            <div class="grid gap-1">
                                <Label>{{ t('Zone') }}</Label>
                                <select v-model="pop.zone_id" :class="sel"><option value="" disabled>—</option><option v-for="z in zones" :key="z.id" :value="z.id">{{ z.label }}</option></select>
                                <InputError :message="pop.errors.zone_id" />
                            </div>
                            <div class="grid gap-1"><Label>{{ t('Name') }}</Label><Input v-model="pop.name" /><InputError :message="pop.errors.name" /></div>
                            <div class="grid gap-1"><Label>{{ t('Address') }}</Label><Input v-model="pop.address" /></div>
                            <Button :disabled="pop.processing">{{ t('Create') }}</Button>
                        </form>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Structure') }}</CardTitle></CardHeader>
                <CardContent class="space-y-4">
                    <p v-if="!tree.length" class="text-sm text-muted-foreground">{{ t('No branches yet.') }}</p>
                    <div v-for="b in tree" :key="b.id" class="rounded-md border p-3">
                        <div class="font-medium">{{ b.name }} <span class="text-sm font-normal text-muted-foreground">{{ b.code }}</span></div>
                        <div v-for="z in b.zones" :key="z.id" class="ml-4 mt-2">
                            <div class="text-sm font-medium">{{ z.name }} <span class="text-muted-foreground">{{ z.code }}</span></div>
                            <ul class="ml-4 list-disc text-sm text-muted-foreground"><li v-for="p in z.pops" :key="p.id">{{ p.name }}</li></ul>
                        </div>
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
