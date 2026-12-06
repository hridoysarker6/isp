<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

interface Row {
    id: number;
    name: string;
    slug: string;
    status: string;
    operating_mode: string;
    plan: string | null;
    subscription: string | null;
    period_end: string | null;
}
defineProps<{ tenants: Row[] }>();
</script>

<template>
    <Head title="ISPs" />
    <CentralLayout>
        <Card>
            <CardHeader><CardTitle class="text-base">ISPs</CardTitle></CardHeader>
            <CardContent>
                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground">
                        <tr><th class="py-1">Name</th><th>Status</th><th>Mode</th><th>Plan</th><th>Subscription</th><th>Period ends</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="t in tenants" :key="t.id" class="border-t">
                            <td class="py-1"><Link :href="`/tenants/${t.id}`" class="font-medium underline-offset-2 hover:underline">{{ t.name }}</Link> <span class="text-muted-foreground">{{ t.slug }}</span></td>
                            <td><Badge variant="secondary">{{ t.status }}</Badge></td>
                            <td>{{ t.operating_mode }}</td>
                            <td>{{ t.plan ?? '—' }}</td>
                            <td>{{ t.subscription ?? '—' }}</td>
                            <td>{{ t.period_end ?? '—' }}</td>
                        </tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>
    </CentralLayout>
</template>
