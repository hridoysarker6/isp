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
import { computed, reactive } from 'vue';

interface Msg { id: number; to_msisdn: string; template_code: string | null; body: string; segments: number; status: string; last_error: string | null; created_at: string }
const props = defineProps<{ templates: Record<string, string>; messages: Msg[]; credit: number }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('SMS'), href: '/admin/sms' }];
const edits = reactive<Record<string, string>>({ ...props.templates });
const save = (code: string) => router.put(route('admin.sms.template', { code }), { body: edits[code] }, { preserveScroll: true });
const top = useForm({ segments: 100 });
const topUp = () => top.post(route('admin.sms.credit'), { preserveScroll: true });
const tone = (s: string) => (s === 'sent' ? 'default' : s === 'failed' ? 'destructive' : 'secondary');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('SMS')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('SMS credit') }}: {{ n(credit) }}</CardTitle></CardHeader>
                <CardContent>
                    <form class="flex items-end gap-2" @submit.prevent="topUp"><Input v-model="top.segments" type="number" class="w-40" /><Button size="sm">{{ t('Add credit') }}</Button></form>
                    <InputError :message="top.errors.segments" />
                </CardContent>
            </Card>
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Message templates') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <div v-for="(_, code) in templates" :key="code" class="space-y-1">
                        <div class="font-mono text-xs text-muted-foreground">{{ code }}</div>
                        <div class="flex gap-2"><textarea v-model="edits[code]" rows="2" class="w-full rounded-md border bg-background p-2 text-sm" /><Button size="sm" variant="outline" @click="save(code)">{{ t('Save') }}</Button></div>
                    </div>
                </CardContent>
            </Card>
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Recent messages') }}</CardTitle></CardHeader>
                <CardContent class="p-0">
                    <p v-if="!messages.length" class="p-4 text-sm text-muted-foreground">{{ t('Nothing sent yet.') }}</p>
                    <table v-else class="w-full text-sm"><tbody>
                        <tr v-for="m in messages" :key="m.id" class="border-b last:border-0">
                            <td class="p-3 font-mono text-xs">{{ m.to_msisdn }}<div class="text-muted-foreground">{{ m.created_at }}</div></td>
                            <td class="p-3">{{ m.body }}<div v-if="m.last_error" class="text-xs text-destructive">{{ m.last_error }}</div></td>
                            <td class="p-3"><Badge :variant="tone(m.status)">{{ t(String(m.status)) }}</Badge></td>
                        </tr>
                    </tbody></table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
