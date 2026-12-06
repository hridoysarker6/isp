<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import CentralLayout from '@/layouts/CentralLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

interface Row { id: number; action: string; result: string; ip: string | null; meta: string | null; created_at: string; who: string | null; tenant: string | null }
const props = defineProps<{
    rows: { data: Row[]; links: { url: string | null; label: string; active: boolean }[] };
    filters: { action: string; result: string };
}>();

// Laravel's pager labels carry HTML entities; show them as plain arrows.
const pageLabel = (s: string) => s.replace('&laquo; ', '‹ ').replace(' &raquo;', ' ›');
const action = ref(props.filters.action);
const denied = ref(props.filters.result === 'denied');
const apply = () => router.get('/audit', { action: action.value || undefined, result: denied.value ? 'denied' : undefined }, { preserveState: true });
</script>

<template>
    <Head title="Audit log" />
    <CentralLayout>
        <Card>
            <CardHeader><CardTitle class="text-base">Platform audit log</CardTitle></CardHeader>
            <CardContent class="space-y-3">
                <form class="flex flex-wrap items-center gap-3" @submit.prevent="apply">
                    <Input v-model="action" class="max-w-xs" placeholder="Search an action, e.g. impersonate" />
                    <label class="flex items-center gap-2 text-sm"><input v-model="denied" type="checkbox" @change="apply" /> Only refused</label>
                    <Button size="sm" variant="outline">Filter</Button>
                </form>
                <table class="w-full text-sm">
                    <thead class="text-left text-muted-foreground"><tr><th class="py-1">When (UTC)</th><th>Who</th><th>ISP</th><th>Action</th><th>Result</th><th>IP</th></tr></thead>
                    <tbody>
                        <tr v-for="r in rows.data" :key="r.id" class="border-t align-top">
                            <td class="py-1 whitespace-nowrap">{{ r.created_at }}</td>
                            <td>{{ r.who ?? '—' }}</td>
                            <td>{{ r.tenant ?? '—' }}</td>
                            <td>{{ r.action }}<div v-if="r.meta" class="font-mono text-xs text-muted-foreground">{{ r.meta }}</div></td>
                            <td><Badge :variant="r.result === 'allowed' ? 'secondary' : 'destructive'">{{ r.result }}</Badge></td>
                            <td class="text-muted-foreground">{{ r.ip ?? '—' }}</td>
                        </tr>
                        <tr v-if="!rows.data.length"><td colspan="6" class="py-3 text-muted-foreground">Nothing matches.</td></tr>
                    </tbody>
                </table>
                <div class="flex flex-wrap gap-1">
                    <template v-for="l in rows.links" :key="l.label">
                        <Link v-if="l.url" :href="l.url" class="rounded border px-2 py-0.5 text-xs" :class="l.active ? 'bg-primary text-primary-foreground' : ''">{{ pageLabel(l.label) }}</Link>
                    </template>
                </div>
            </CardContent>
        </Card>
    </CentralLayout>
</template>
