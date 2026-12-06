<script setup lang="ts">
import { SidebarGroup, SidebarGroupLabel, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { useI18n } from '@/lib/i18n';
import type { NavGroup, SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{
    groups: NavGroup[];
}>();

const page = usePage<SharedData>();
const { t } = useI18n();
const isActive = (href: string) => page.url === href || page.url.startsWith(href + '/') || page.url.startsWith(href + '?');

// Only what this person may use; a group with nothing left disappears.
const visible = computed(() =>
    props.groups
        .map((g) => ({ ...g, items: g.items.filter((i) => !i.permission || page.props.permissions.includes(i.permission)) }))
        .filter((g) => g.items.length > 0),
);
</script>

<template>
    <SidebarGroup v-for="group in visible" :key="group.label" class="px-2 py-0">
        <SidebarGroupLabel>{{ t(group.label) }}</SidebarGroupLabel>
        <SidebarMenu>
            <SidebarMenuItem v-for="item in group.items" :key="item.title">
                <SidebarMenuButton as-child :is-active="isActive(item.href)" :tooltip="t(item.title)">
                    <Link :href="item.href">
                        <component :is="item.icon" v-if="item.icon" />
                        <span>{{ t(item.title) }}</span>
                    </Link>
                </SidebarMenuButton>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
</template>
