<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

interface Mapping { id: number; router: string; private_ip: string; public_ip: string; port_start: number; port_end: number; effective_from: string; effective_to: string | null }
interface Hit { connection_id: number | null; username: string | null; ip: string | null; started_at: string; ended_at: string | null; customer: string | null }
defineProps<{ mappings: Mapping[]; routers: { id: number; name: string }[]; result: { rows: Hit[]; query: { ip: string; port: number | null; at: string } } | null }>();

const { t } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('IP log'), href: '/admin/compliance' }];
const sel = 'h-9 rounded-md border bg-background px-2 text-sm';

const q = useForm({ ip: '', port: '' as number | '', at: new Date().toISOString().slice(0, 19).replace('T', ' '), reason: '' });
const m = useForm({ router_id: '' as number | '', private_ip: '', public_ip: '', port_start: 1024 as number | '', port_end: 2047 as number | '' });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('IP log')" />
        <div class="space-y-6 p-4">
            <InputError :message="errors.user || errors.permission" />
            <p v-if="errors.step_up" class="rounded-md border p-3 text-sm">{{ t('This needs a fresh password check. Confirm your password on the Staff page, then try again.') }}</p>
            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Who had this IP?') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <p class="text-sm text-muted-foreground">{{ t('Every lookup is recorded with your name and reason. Time is UTC.') }}</p>
                    <form class="grid gap-3 md:grid-cols-4" @submit.prevent="q.post(route('admin.compliance.lookup'), { preserveScroll: true })">
                        <div class="grid gap-1"><Label>IP</Label><Input v-model="q.ip" /><InputError :message="q.errors.ip" /></div>
                        <div class="grid gap-1"><Label>{{ t('Port (optional)') }}</Label><Input v-model="q.port" type="number" /></div>
                        <div class="grid gap-1"><Label>{{ t('Time (UTC)') }}</Label><Input v-model="q.at" /><InputError :message="q.errors.at" /></div>
                        <div class="grid gap-1"><Label>{{ t('Reason') }}</Label><Input v-model="q.reason" /><InputError :message="q.errors.reason" /></div>
                        <div class="md:col-span-4"><Button :disabled="q.processing">{{ t('Look up') }}</Button></div>
                    </form>
                    <div v-if="result">
                        <p v-if="!result.rows.length" class="text-sm">{{ t('No customer found for that IP at that time.') }}</p>
                        <table v-else class="w-full text-sm">
                            <tbody>
                                <tr v-for="(r, i) in result.rows" :key="i" class="border-b last:border-0">
                                    <td class="p-2">{{ r.customer }}</td><td class="p-2 font-mono text-xs">{{ r.username }}</td>
                                    <td class="p-2 font-mono text-xs">{{ r.ip }}</td><td class="p-2 text-xs text-muted-foreground">{{ r.started_at }} → {{ r.ended_at ?? t('still online') }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('CGNAT port blocks') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <form class="grid gap-3 md:grid-cols-6" @submit.prevent="m.post(route('admin.compliance.mapping'), { preserveScroll: true })">
                        <select v-model="m.router_id" :class="sel"><option value="">{{ t('Router') }}</option><option v-for="r in routers" :key="r.id" :value="r.id">{{ r.name }}</option></select>
                        <Input v-model="m.private_ip" :placeholder="t('Private IP or 100.64.1.0/28')" />
                        <Input v-model="m.public_ip" :placeholder="t('Public IP')" />
                        <Input v-model="m.port_start" type="number" /><Input v-model="m.port_end" type="number" />
                        <Button :disabled="m.processing">{{ t('Add') }}</Button>
                    </form>
                    <InputError :message="m.errors.private_ip || m.errors.public_ip" />
                    <p v-if="!mappings.length" class="text-sm text-muted-foreground">{{ t('No port blocks yet.') }}</p>
                    <table v-else class="w-full text-sm">
                        <tbody>
                            <tr v-for="x in mappings" :key="x.id" class="border-b last:border-0">
                                <td class="p-2">{{ x.router }}</td><td class="p-2 font-mono text-xs">{{ x.private_ip }}</td>
                                <td class="p-2 font-mono text-xs">{{ x.public_ip }}:{{ x.port_start }}-{{ x.port_end }}</td>
                                <td class="p-2 text-xs text-muted-foreground">{{ x.effective_from }} → {{ x.effective_to ?? t('now') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
