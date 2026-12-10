<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import StepUpCard from '@/components/StepUpCard.vue';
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
interface Gateway { url: string; method: string; format: string; number_format: string; success_text: string; param_names: string[]; last_test_at: string | null; last_test_ok: boolean | null; last_test_message: string | null }
const props = defineProps<{ templates: Record<string, string>; messages: Msg[]; credit: number; gateway: Gateway | null }>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('SMS'), href: '/admin/sms' }];
const edits = reactive<Record<string, string>>({ ...props.templates });
const save = (code: string) => router.put(route('admin.sms.template', { code }), { body: edits[code] }, { preserveScroll: true });
const top = useForm({ segments: 100 });
const topUp = () => top.post(route('admin.sms.credit'), { preserveScroll: true });
const provider = useForm({
    url: props.gateway?.url ?? '',
    method: props.gateway?.method ?? 'post',
    format: props.gateway?.format ?? 'form',
    number_format: props.gateway?.number_format ?? 'international',
    success_text: props.gateway?.success_text ?? '',
    params: '',
});
const saveProvider = () => provider.put(route('admin.sms.gateway'), { preserveScroll: true, onSuccess: () => provider.reset('params') });
const trial = useForm({ phone: '' });
const sendTest = () => trial.post(route('admin.sms.gateway.test'), { preserveScroll: true });
const example = 'api_key=YOUR-KEY\nsenderid=YOUR-SENDER\nnumber={to}\nmessage={message}';
const tone = (s: string) => (s === 'sent' ? 'default' : s === 'failed' ? 'destructive' : 'secondary');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('SMS')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <StepUpCard />
            <InputError :message="errors.user" />
            <Card v-if="gateway">
                <CardHeader>
                    <CardTitle class="flex items-center gap-2 text-base">
                        {{ t('SMS provider') }}
                        <Badge :variant="gateway.last_test_ok ? 'default' : 'secondary'">{{ gateway.last_test_ok ? t('Ready') : t('Not sending yet') }}</Badge>
                    </CardTitle>
                </CardHeader>
                <CardContent class="space-y-4 text-sm">
                    <p class="text-muted-foreground">{{ t('Take the address and parameter names from your SMS provider\'s API page. Messages go out only after a test SMS succeeds.') }}</p>
                    <form class="grid gap-3 md:grid-cols-3" @submit.prevent="saveProvider">
                        <label class="space-y-1 md:col-span-3"><span>{{ t('API address') }}</span><Input v-model="provider.url" placeholder="https://provider.example/api/send" /><InputError :message="provider.errors.url" /></label>
                        <label class="space-y-1"><span>{{ t('Request method') }}</span><select v-model="provider.method" class="h-9 w-full rounded-md border bg-background px-2"><option value="post">POST</option><option value="get">GET</option></select></label>
                        <label class="space-y-1"><span>{{ t('POST body') }}</span><select v-model="provider.format" class="h-9 w-full rounded-md border bg-background px-2" :disabled="provider.method === 'get'"><option value="form">Form</option><option value="json">JSON</option></select></label>
                        <label class="space-y-1"><span>{{ t('Number format') }}</span><select v-model="provider.number_format" class="h-9 w-full rounded-md border bg-background px-2"><option value="international">8801XXXXXXXXX</option><option value="local">01XXXXXXXXX</option></select></label>
                        <label class="space-y-1 md:col-span-3">
                            <span>{{ t('Parameters, one per line') }}</span>
                            <textarea v-model="provider.params" rows="5" class="w-full rounded-md border bg-background p-2 font-mono text-xs" :placeholder="example" autocomplete="off" />
                            <span v-if="gateway.param_names.length" class="block text-xs text-muted-foreground">{{ t('Saved') }}: {{ gateway.param_names.join(', ') }}. {{ t('Leave empty to keep them.') }}</span>
                        </label>
                        <label class="space-y-1 md:col-span-3"><span>{{ t('Text in the reply that means success (optional)') }}</span><Input v-model="provider.success_text" /></label>
                        <div><Button size="sm" :disabled="provider.processing">{{ t('Save') }}</Button></div>
                    </form>
                    <form class="flex flex-wrap items-end gap-2 border-t pt-4" @submit.prevent="sendTest">
                        <label class="space-y-1"><span>{{ t('Your mobile number') }}</span><Input v-model="trial.phone" class="w-48" placeholder="01XXXXXXXXX" /></label>
                        <Button size="sm" variant="outline" :disabled="trial.processing">{{ t('Send test SMS') }}</Button>
                        <InputError :message="trial.errors.phone" />
                    </form>
                    <p v-if="gateway.last_test_message" :class="gateway.last_test_ok ? 'text-muted-foreground' : 'text-destructive'">{{ t(gateway.last_test_message) }}</p>
                </CardContent>
            </Card>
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
