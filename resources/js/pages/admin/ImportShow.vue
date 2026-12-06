<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Summary {
    total: number; valid: number; errors: number; warnings: number; due_minor: number; advance_minor: number;
    unmapped_packages: Record<string, number>; unmapped_statuses: Record<string, number>; error_kinds: Record<string, number>;
}
interface Batch {
    id: number; filename: string; status: string; row_count: number; headers: string[];
    mapping: { columns: Record<string, string>; package_map: Record<string, number>; status_map: Record<string, string>; date_format: string };
    summary: Summary | null; sample: Record<string, string>[]; problems: { row: number; errors: string[] }[]; fields: string[];
}
const props = defineProps<{ batch: Batch; packages: { id: number; name: string; code: string }[] }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Import customers'), href: '/admin/imports' }, { title: props.batch.filename, href: `/admin/imports/${props.batch.id}` }];
const taka = (minor: number) => `৳${n(Math.trunc(minor / 100))}`;
const required = ['name', 'phone', 'package'];

const form = useForm({
    columns: { ...Object.fromEntries(props.batch.fields.map((f) => [f, ''])), ...props.batch.mapping.columns } as Record<string, string>,
    package_map: { ...props.batch.mapping.package_map } as Record<string, number | ''>,
    status_map: { ...props.batch.mapping.status_map } as Record<string, string>,
    date_format: props.batch.mapping.date_format,
});
const summary_packages = () => Object.keys(props.batch.summary?.unmapped_packages ?? {});
const summary_statuses = () => Object.keys(props.batch.summary?.unmapped_statuses ?? {});
const locked = computed(() => props.batch.status === 'committed');
const save = () => form.put(route('admin.imports.mapping', { batch: props.batch.id }), { preserveScroll: true });
const post = (name: string, data: Record<string, boolean> = {}) => router.post(route(name, { batch: props.batch.id }), data, { preserveScroll: true });
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Import')" />
        <div class="space-y-6 p-4">
            <InputError :message="errors.migration" />
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-lg font-medium">{{ batch.filename }}</h1>
                <Badge variant="secondary">{{ n(batch.row_count) }} {{ t('rows') }}</Badge><Badge>{{ t(String(batch.status)) }}</Badge>
            </div>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('1. Match columns') }}</CardTitle></CardHeader>
                <CardContent class="space-y-4">
                    <div class="grid gap-3 md:grid-cols-3">
                        <div v-for="f in batch.fields" :key="f" class="grid gap-1">
                            <Label>{{ f }} <span v-if="required.includes(f)" class="text-destructive">*</span></Label>
                            <select v-model="form.columns[f]" :class="sel" :disabled="locked"><option value="">—</option><option v-for="h in batch.headers" :key="h" :value="h">{{ h }}</option></select>
                        </div>
                        <div class="grid gap-1">
                            <Label>{{ t('Date order') }}</Label>
                            <select v-model="form.date_format" :class="sel" :disabled="locked"><option value="dmy">dd/mm/yyyy</option><option value="mdy">mm/dd/yyyy</option></select>
                        </div>
                    </div>

                    <div v-if="summary_packages().length" class="space-y-2">
                        <div class="text-sm font-medium">{{ t('Packages not recognised — choose ours') }}</div>
                        <div v-for="p in summary_packages()" :key="p" class="flex items-center gap-2 text-sm">
                            <span class="w-48 truncate">{{ p }}</span>
                            <select v-model="form.package_map[p]" :class="sel"><option value="">—</option><option v-for="x in packages" :key="x.id" :value="x.id">{{ x.name }}</option></select>
                        </div>
                    </div>
                    <div v-if="summary_statuses().length" class="space-y-2">
                        <div class="text-sm font-medium">{{ t('Statuses not recognised — choose ours') }}</div>
                        <div v-for="s in summary_statuses()" :key="s" class="flex items-center gap-2 text-sm">
                            <span class="w-48 truncate">{{ s }}</span>
                            <select v-model="form.status_map[s]" :class="sel"><option value="">—</option><option v-for="x in ['new', 'active', 'left', 'blocked']" :key="x" :value="x">{{ t(x) }}</option></select>
                        </div>
                    </div>
                    <InputError :message="errors.migration" />
                    <Button v-if="!locked" :disabled="form.processing" @click="save">{{ t('Save matching') }}</Button>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('2. Check (nothing is created yet)') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <Button v-if="!locked" variant="outline" @click="post('admin.imports.check')">{{ t('Run check') }}</Button>
                    <div v-if="batch.summary" class="space-y-3 text-sm">
                        <div class="flex flex-wrap gap-2">
                            <Badge>{{ n(batch.summary.valid) }} {{ t('ready') }}</Badge>
                            <Badge :variant="batch.summary.errors ? 'destructive' : 'secondary'">{{ n(batch.summary.errors) }} {{ t('with errors') }}</Badge>
                            <Badge variant="secondary">{{ n(batch.summary.warnings) }} {{ t('warnings') }}</Badge>
                            <Badge variant="outline">{{ t('Due') }} {{ taka(batch.summary.due_minor) }}</Badge>
                            <Badge variant="outline">{{ t('Advance') }} {{ taka(batch.summary.advance_minor) }}</Badge>
                        </div>
                        <ul v-if="Object.keys(batch.summary.error_kinds).length" class="list-disc pl-5 text-muted-foreground">
                            <li v-for="(c, k) in batch.summary.error_kinds" :key="k">{{ k }}: {{ n(c) }}</li>
                        </ul>
                        <div v-if="batch.problems.length" class="max-h-48 overflow-auto rounded-md border p-2">
                            <div v-for="p in batch.problems" :key="p.row" class="text-muted-foreground">{{ t('Row') }} {{ n(p.row) }}: {{ p.errors.join(', ') }}</div>
                        </div>
                        <a v-if="batch.summary.errors" :href="route('admin.imports.errors', { batch: batch.id })" class="underline">{{ t('Download problem rows (CSV)') }}</a>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('3. Import') }}</CardTitle></CardHeader>
                <CardContent class="flex flex-wrap gap-2">
                    <Button v-if="batch.status === 'checked' && batch.summary && !batch.summary.errors" @click="post('admin.imports.commit')">{{ t('Import all') }} ({{ n(batch.summary.valid) }})</Button>
                    <Button v-if="batch.status === 'checked' && batch.summary?.errors && batch.summary.valid" variant="outline" @click="post('admin.imports.commit', { allow_partial: true })">{{ t('Import only the good rows') }} ({{ n(batch.summary.valid) }})</Button>
                    <Button v-if="batch.status === 'committed'" variant="destructive" @click="post('admin.imports.undo')">{{ t('Undo this import') }}</Button>
                    <p class="w-full text-xs text-muted-foreground">{{ t('Importing sends no SMS and changes no router. Old dues stay in a holding table until the financial cut-off.') }}</p>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('First rows of the file') }}</CardTitle></CardHeader>
                <CardContent class="overflow-auto">
                    <table class="w-full text-xs">
                        <thead><tr class="text-left text-muted-foreground"><th v-for="h in batch.headers" :key="h" class="p-1">{{ h }}</th></tr></thead>
                        <tbody><tr v-for="(r, i) in batch.sample" :key="i"><td v-for="h in batch.headers" :key="h" class="p-1">{{ r[h] }}</td></tr></tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
