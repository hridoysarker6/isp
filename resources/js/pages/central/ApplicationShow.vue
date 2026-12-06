<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted } from 'vue';

interface Application {
    id: number;
    isp_name: string;
    slug: string;
    owner_name: string;
    owner_phone: string;
    owner_email: string;
    status: string;
    reject_reason: string | null;
    tenant_id: number | null;
    ip: string | null;
    created_at: string;
    email_verified_at: string | null;
    reviewed_at: string | null;
}
const props = defineProps<{ application: Application; progress: { step: string; status: string; error: string | null }[]; baseDomain: string; can: { manage: boolean } }>();

const when = (iso: string | null) => (iso === null ? 'not yet' : iso.slice(0, 16).replace('T', ' ') + ' UTC');
const reject = useForm({ reason: '' });
const actionError = computed(() => (usePage().props.errors as Record<string, string> | undefined)?.action);
const act = (path: string) => router.post(`/applications/${props.application.id}/${path}`, {}, { preserveScroll: true });

const stepNames: Record<string, string> = {
    create_database: 'Create database and user',
    migrate: 'Run migrations',
    seed: 'Seed roles and defaults',
    create_data_key: 'Create encryption key',
    create_admin: 'Create owner account',
    activate: 'Activate ISP',
    finish_application: 'Start trial and notify owner',
};

// While provisioning runs, look again every few seconds.
let timer: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    timer = setInterval(() => {
        if (props.application.status === 'approved') router.reload({ only: ['application', 'progress'] });
    }, 3000);
});
onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <Head :title="application.isp_name" />
    <CentralLayout>
        <Link href="/applications" class="text-sm text-muted-foreground hover:text-foreground">← Applications</Link>
        <Card>
            <CardHeader><CardTitle class="flex items-center gap-3 text-base">{{ application.isp_name }} <Badge variant="secondary">{{ application.status }}</Badge></CardTitle></CardHeader>
            <CardContent class="grid gap-1 text-sm">
                <p><span class="text-muted-foreground">Domain:</span> {{ application.slug }}.{{ baseDomain }}</p>
                <p><span class="text-muted-foreground">Owner:</span> {{ application.owner_name }} · {{ application.owner_phone }} · {{ application.owner_email }}</p>
                <p><span class="text-muted-foreground">Applied:</span> {{ when(application.created_at) }} from {{ application.ip ?? '—' }}</p>
                <p><span class="text-muted-foreground">Email verified:</span> {{ when(application.email_verified_at) }}</p>
                <p v-if="application.reject_reason"><span class="text-muted-foreground">Rejected:</span> {{ application.reject_reason }}</p>
                <InputError :message="actionError" />
            </CardContent>
        </Card>

        <Card v-if="application.status === 'pending_review' && can.manage">
            <CardHeader><CardTitle class="text-base">Decision</CardTitle></CardHeader>
            <CardContent class="grid gap-4">
                <div><Button @click="act('approve')">Approve and create ISP</Button></div>
                <form class="grid gap-2" @submit.prevent="reject.post(`/applications/${application.id}/reject`, { preserveScroll: true })">
                    <Input v-model="reject.reason" placeholder="Reason shown to the applicant" required />
                    <InputError :message="reject.errors.reason" />
                    <div><Button variant="destructive" :disabled="reject.processing">Reject</Button></div>
                </form>
            </CardContent>
        </Card>

        <Card v-if="progress.length">
            <CardHeader><CardTitle class="text-base">Provisioning</CardTitle></CardHeader>
            <CardContent class="space-y-1 text-sm">
                <div v-for="p in progress" :key="p.step" class="flex items-start gap-3 border-t py-1 first:border-t-0">
                    <Badge :variant="p.status === 'failed' ? 'destructive' : p.status === 'done' ? 'secondary' : 'default'">{{ p.status }}</Badge>
                    <div><p>{{ stepNames[p.step] ?? p.step }}</p><p v-if="p.error" class="text-xs text-destructive">{{ p.error }}</p></div>
                </div>
                <div v-if="(application.status === 'failed' || application.status === 'approved') && can.manage" class="pt-2"><Button size="sm" variant="outline" @click="act('retry')">Retry</Button></div>
            </CardContent>
        </Card>
    </CentralLayout>
</template>
