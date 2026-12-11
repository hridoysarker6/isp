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
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';

interface Row {
    id: string; type: string; requester: string; reason: string | null; asked_at: string; expires_at: string;
    customer: string | null; reference: string | null; amount_minor: number | null; until: string | null; days: number | null;
}
interface Waiting extends Row { mine: boolean; can_decide: boolean }
interface Past extends Row { status: string; decided_by: string | null; decision_note: string | null }
defineProps<{ waiting: Waiting[]; history: Past[] }>();

const { t, n, dateTime } = useI18n();
const taka = (minor: number) => `৳${n((minor / 100).toFixed(2).replace(/\.00$/, ''))}`;
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Approvals'), href: '/admin/approvals' }];

const notes = reactive<Record<string, string>>({});
const decide = (id: string, what: 'approve' | 'reject') =>
    router.post(route(`admin.approvals.${what}`, { approval: id }), { note: notes[id] ?? '' }, { preserveScroll: true });
const cancel = (id: string) => router.post(route('admin.approvals.cancel', { approval: id }), {}, { preserveScroll: true });

const title = (r: Row) => (r.type === 'payment.refund' ? t('Refund') : r.type === 'discount.grant' ? t('Discount') : t('Promise to pay'));
const statusLabel: Record<string, string> = { executed: 'Approved', rejected: 'Refused', cancelled: 'Taken back', expired: 'Expired', approved: 'Approved' };
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Approvals')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <StepUpCard />
            <InputError :message="errors.user || errors.note" />

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Waiting for a decision') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3">
                    <p v-if="!waiting.length" class="text-sm text-muted-foreground">{{ t('Nothing is waiting.') }}</p>
                    <div v-for="r in waiting" :key="r.id" class="space-y-2 rounded-md border p-3 text-sm">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-medium">{{ title(r) }}<template v-if="r.amount_minor !== null"> · {{ taka(r.amount_minor) }}</template><template v-if="r.until"> · {{ r.until }} ({{ n(r.days ?? 0) }} {{ t('days') }})</template></span>
                            <span class="text-xs text-muted-foreground">{{ r.requester }} · {{ dateTime(r.asked_at) }}</span>
                        </div>
                        <div>{{ r.customer }}<span v-if="r.reference" class="text-muted-foreground"> · {{ r.reference }}</span></div>
                        <div v-if="r.reason" class="text-muted-foreground">{{ r.reason }}</div>
                        <div v-if="r.can_decide" class="flex flex-wrap items-center gap-2">
                            <Input v-model="notes[r.id]" class="h-8 w-72" :placeholder="t('Why? (needed)')" />
                            <Button size="sm" :disabled="!notes[r.id]?.trim()" @click="decide(r.id, 'approve')">{{ t('Approve') }}</Button>
                            <Button size="sm" variant="outline" :disabled="!notes[r.id]?.trim()" @click="decide(r.id, 'reject')">{{ t('Refuse') }}</Button>
                        </div>
                        <div v-else-if="r.mine" class="flex items-center gap-2">
                            <Badge variant="outline">{{ t('Waiting for someone else') }}</Badge>
                            <Button size="sm" variant="ghost" @click="cancel(r.id)">{{ t('Take it back') }}</Button>
                        </div>
                    </div>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Earlier requests') }}</CardTitle></CardHeader>
                <CardContent>
                    <p v-if="!history.length" class="text-sm text-muted-foreground">{{ t('Nothing yet.') }}</p>
                    <div v-for="r in history" :key="r.id" class="flex flex-wrap items-center justify-between gap-2 border-b py-2 text-sm last:border-0">
                        <span>{{ title(r) }}<template v-if="r.amount_minor !== null"> · {{ taka(r.amount_minor) }}</template><template v-if="r.until"> · {{ r.until }}</template> · {{ r.customer }}</span>
                        <span class="flex items-center gap-2 text-xs text-muted-foreground">
                            {{ r.requester }}<template v-if="r.decided_by"> → {{ r.decided_by }}: {{ r.decision_note }}</template>
                            <Badge :variant="r.status === 'executed' ? 'secondary' : 'outline'">{{ t(statusLabel[r.status] ?? r.status) }}</Badge>
                        </span>
                    </div>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
