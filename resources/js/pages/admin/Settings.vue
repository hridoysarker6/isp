<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { GROUP_LABELS, OPTION_LABELS, SETTING_LABELS } from '@/lib/settingLabels';
import { type BreadcrumbItem } from '@/types';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Item { key: string; type: string; options: string[]; min: number | null; max: number | null; sensitive: boolean; value: unknown; default: unknown }
defineProps<{ groups: { group: string; editable: boolean; items: Item[] }[]; presets: string[] }>();

const { t } = useI18n();
const option = (o: string) => t(OPTION_LABELS[o] ?? o);
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Settings'), href: '/admin/settings' }];
const sel = 'h-8 rounded-md border bg-background px-2 text-sm';

const save = (key: string, value: string | number | boolean) => router.put(route('admin.settings.update'), { key, value }, { preserveScroll: true });
const preset = (name: string) => {
    if (confirm(t('Apply this preset? It changes several billing settings from today.'))) router.post(route('admin.settings.preset'), { preset: name }, { preserveScroll: true });
};
const text = (e: Event) => (e.target as HTMLInputElement).value;
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Settings')" />
        <div class="space-y-6 p-4">
            <InputError :message="errors.user" />
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Quick start presets') }}</CardTitle></CardHeader>
                <CardContent class="flex flex-wrap gap-2">
                    <Button v-for="p in presets" :key="p" size="sm" variant="outline" @click="preset(p)">{{ option(p) }}</Button>
                </CardContent>
            </Card>

            <Card v-for="g in groups" :key="g.group">
                <CardHeader><CardTitle class="text-sm text-muted-foreground">{{ t(GROUP_LABELS[g.group] ?? g.group) }}<Badge v-if="!g.editable" variant="outline" class="ml-2">{{ t('view only') }}</Badge></CardTitle></CardHeader>
                <CardContent class="space-y-2">
                    <div v-for="i in g.items" :key="i.key" class="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <span class="flex flex-col"><span>{{ t(SETTING_LABELS[i.key] ?? i.key) }}</span><span class="font-mono text-[10px] text-muted-foreground">{{ i.key }}</span></span>
                        <span v-if="i.sensitive" class="text-muted-foreground">••••</span>
                        <select v-else-if="i.type === 'enum'" :class="sel" :disabled="!g.editable" :value="i.value" @change="save(i.key, text($event))">
                            <option v-for="o in i.options" :key="o" :value="o">{{ option(o) }}</option>
                        </select>
                        <input v-else-if="i.type === 'bool'" type="checkbox" :disabled="!g.editable" :checked="i.value === true" @change="save(i.key, ($event.target as HTMLInputElement).checked)" />
                        <Input v-else-if="i.type === 'int' || i.type === 'minor'" class="h-8 w-32" type="number" :disabled="!g.editable" :min="i.min ?? 0" :max="i.max ?? undefined" :model-value="String(i.value)" @change="save(i.key, text($event))" />
                        <Input v-else class="h-8 w-64" :disabled="!g.editable" :model-value="String(i.value ?? '')" @change="save(i.key, text($event))" />
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
