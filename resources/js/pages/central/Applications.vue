<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

interface Row {
    id: number;
    isp_name: string;
    slug: string;
    owner_name: string;
    owner_email: string;
    status: string;
    created_at: string;
}
defineProps<{ applications: Row[]; baseDomain: string }>();

const labels: Record<string, string> = {
    pending_email: 'Awaiting email',
    pending_review: 'Needs review',
    approved: 'Provisioning',
    active: 'Active',
    failed: 'Failed',
    rejected: 'Rejected',
};
</script>

<template>
    <Head title="Applications" />
    <CentralLayout>
        <Card>
            <CardHeader><CardTitle class="text-base">ISP applications</CardTitle></CardHeader>
            <CardContent>
                <p v-if="applications.length === 0" class="text-sm text-muted-foreground">No applications yet.</p>
                <table v-else class="w-full text-sm">
                    <thead class="text-left text-muted-foreground">
                        <tr><th class="py-1">ISP</th><th>Owner</th><th>Status</th><th>Applied</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="a in applications" :key="a.id" class="border-t">
                            <td class="py-1"><Link :href="`/applications/${a.id}`" class="font-medium underline-offset-2 hover:underline">{{ a.isp_name }}</Link> <span class="text-muted-foreground">{{ a.slug }}.{{ baseDomain }}</span></td>
                            <td>{{ a.owner_name }} <span class="text-muted-foreground">{{ a.owner_email }}</span></td>
                            <td><Badge :variant="a.status === 'pending_review' ? 'default' : a.status === 'failed' || a.status === 'rejected' ? 'destructive' : 'secondary'">{{ labels[a.status] ?? a.status }}</Badge></td>
                            <td>{{ a.created_at.slice(0, 16).replace('T', ' ') }} UTC</td>
                        </tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>
    </CentralLayout>
</template>
