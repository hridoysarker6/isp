<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

interface Meter { key: string; label: string; used: number; limit: number; pct: number; level: string }
interface Row { id: number; name: string; slug: string; status: string; plan: string; as_of: string; meters: Meter[]; worst: number }
defineProps<{ rows: Row[]; warn_at: number }>();
const bar = (l: string) => (l === 'ok' ? 'bg-emerald-600' : l === 'warn' ? 'bg-amber-500' : 'bg-destructive');
</script>

<template>
    <Head title="Usage alerts" />
    <CentralLayout>
        <Card>
            <CardHeader>
                <CardTitle class="text-base">Usage alerts</CardTitle>
                <p class="text-sm text-muted-foreground">ISPs at {{ warn_at }}% or more of what their plan includes, from the latest daily snapshot. Past the customer allowance is billed as extra, not blocked.</p>
            </CardHeader>
            <CardContent class="space-y-4">
                <p v-if="!rows.length" class="text-sm text-muted-foreground">No ISP is close to a limit.</p>
                <div v-for="r in rows" :key="r.id" class="rounded-md border p-3 text-sm">
                    <div class="mb-2 flex items-center justify-between">
                        <span><Link :href="`/tenants/${r.id}`" class="font-medium underline-offset-2 hover:underline">{{ r.name }}</Link> <span class="text-muted-foreground">{{ r.slug }} · {{ r.plan }}</span></span>
                        <span class="flex items-center gap-2"><Badge variant="secondary">{{ r.status }}</Badge><span class="text-xs text-muted-foreground">as of {{ r.as_of }}</span></span>
                    </div>
                    <div v-for="m in r.meters" :key="m.key" class="mb-1 flex items-center gap-2">
                        <span class="w-36">{{ m.label }}</span>
                        <div class="h-3 flex-1 rounded bg-muted"><div class="h-3 rounded" :class="bar(m.level)" :style="{ width: Math.min(100, m.pct) + '%' }" /></div>
                        <span class="w-28 text-right">{{ m.used }} / {{ m.limit }}</span>
                        <span class="w-24 text-right" :class="m.level === 'ok' ? 'text-muted-foreground' : m.level === 'warn' ? 'text-amber-600' : 'text-destructive'">{{ m.level === 'over' ? 'extra charge' : m.level === 'full' ? 'at the limit' : m.level === 'warn' ? 'nearly full' : '' }}</span>
                    </div>
                </div>
            </CardContent>
        </Card>
    </CentralLayout>
</template>
