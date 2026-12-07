<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

defineProps<{ batches: { id: number; filename: string; status: string; row_count: number; created_at: string }[] }>();

const { t, n, dateTime } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Import customers'), href: '/admin/imports' }];
const form = useForm<{ file: File | null }>({ file: null });
const upload = () => form.post(route('admin.imports.upload'), { forceFormData: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Import customers')" />
        <div class="space-y-6 p-4">
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Upload a file') }}</CardTitle></CardHeader>
                <CardContent class="space-y-2">
                    <form class="flex flex-wrap items-center gap-2" @submit.prevent="upload">
                        <input type="file" accept=".csv,.xlsx" class="text-sm" @change="form.file = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                        <Button :disabled="!form.file || form.processing">{{ t('Upload') }}</Button>
                        <Button as="a" :href="route('admin.imports.sample')" variant="outline" type="button">{{ t('Download sample file') }}</Button>
                    </form>
                    <InputError :message="errors.migration || form.errors.file" />
                    <p class="text-xs text-muted-foreground">{{ t('Excel (.xlsx) or CSV in UTF-8. The first row must be the column headings. Nothing is created until you confirm.') }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Previous imports') }}</CardTitle></CardHeader>
                <CardContent class="space-y-2">
                    <p v-if="!batches.length" class="text-sm text-muted-foreground">{{ t('No imports yet.') }}</p>
                    <Link v-for="b in batches" :key="b.id" :href="route('admin.imports.show', { batch: b.id })" class="flex flex-wrap items-center gap-2 rounded-md border p-3 text-sm hover:bg-muted/50">
                        <span class="font-medium">{{ b.filename }}</span>
                        <Badge variant="secondary">{{ n(b.row_count) }} {{ t('rows') }}</Badge>
                        <Badge>{{ t(String(b.status)) }}</Badge>
                        <span class="ml-auto text-muted-foreground">{{ dateTime(b.created_at) }}</span>
                    </Link>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
