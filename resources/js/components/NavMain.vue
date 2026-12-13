<script setup lang="ts">
import { SidebarGroup, SidebarMenu, SidebarMenuButton, SidebarMenuItem, useSidebar } from '@/components/ui/sidebar';
import { useI18n } from '@/lib/i18n';
import type { NavGroup, SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronRight } from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';

const props = defineProps<{
    groups: NavGroup[];
    /** localStorage key for which groups are folded; each menu (ISP, platform) keeps its own */
    storageKey?: string;
}>();

const page = usePage<SharedData>();
const { t } = useI18n();
const { state, isMobile } = useSidebar();
const isActive = (href: string) => page.url === href || page.url.startsWith(href + '/') || page.url.startsWith(href + '?');

// Only what this person may use; a group with nothing left disappears.
const visible = computed(() =>
    props.groups
        .map((g) => ({ ...g, items: g.items.filter((i) => !i.permission || page.props.permissions.includes(i.permission)) }))
        .filter((g) => g.items.length > 0),
);

// Folded groups are remembered; the group of the open page always stays unfolded so the active item is in sight.
const key = computed(() => props.storageKey ?? 'nav-folded');
const folded = ref<string[]>([]);
onMounted(() => {
    try {
        const saved: unknown = JSON.parse(localStorage.getItem(key.value) ?? '[]');
        folded.value = Array.isArray(saved) ? saved.filter((v): v is string => typeof v === 'string') : [];
    } catch {
        folded.value = [];
    }
});
watch(folded, (v) => localStorage.setItem(key.value, JSON.stringify(v)), { deep: true });

const iconRail = computed(() => state.value === 'collapsed' && !isMobile.value);
const hasActive = (g: NavGroup) => g.items.some((i) => isActive(i.href));
// a group with one or two items needs no folding
const foldable = (g: NavGroup) => g.items.length > 2;
// on the icon rail every icon shows, there is no room for group headers
const isOpen = (g: NavGroup) => iconRail.value || !foldable(g) || hasActive(g) || !folded.value.includes(g.label);
const toggle = (g: NavGroup) => {
    folded.value = folded.value.includes(g.label) ? folded.value.filter((l) => l !== g.label) : [...folded.value, g.label];
};
</script>

<template>
    <SidebarGroup v-for="group in visible" :key="group.label" class="px-2 py-0.5">
        <button
            v-if="foldable(group)"
            type="button"
            class="flex h-8 w-full items-center gap-2 rounded-md px-2 text-[11px] font-semibold uppercase tracking-wider text-sidebar-foreground/55 outline-none ring-sidebar-ring transition-[margin,opacity,color] duration-200 hover:text-sidebar-foreground focus-visible:ring-2 group-data-[collapsible=icon]:-mt-8 group-data-[collapsible=icon]:opacity-0"
            :aria-expanded="isOpen(group)"
            @click="toggle(group)"
        >
            <span class="flex-1 text-left">{{ t(group.label) }}</span>
            <span v-if="!isOpen(group)" class="rounded-full bg-sidebar-foreground/10 px-1.5 text-[10px] font-medium tracking-normal">{{ group.items.length }}</span>
            <ChevronRight class="size-3.5 transition-transform duration-200" :class="isOpen(group) ? 'rotate-90' : ''" />
        </button>
        <div
            v-else
            class="flex h-8 items-center px-2 text-[11px] font-semibold uppercase tracking-wider text-sidebar-foreground/55 transition-[margin,opacity] duration-200 group-data-[collapsible=icon]:-mt-8 group-data-[collapsible=icon]:opacity-0"
        >
            {{ t(group.label) }}
        </div>
        <div class="grid transition-[grid-template-rows] duration-200 ease-out" :class="isOpen(group) ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]'">
            <div class="overflow-hidden">
                <SidebarMenu class="gap-0.5 pb-1">
                    <SidebarMenuItem v-for="item in group.items" :key="item.title">
                        <SidebarMenuButton
                            as-child
                            :is-active="isActive(item.href)"
                            :tooltip="t(item.title)"
                            :tabindex="isOpen(group) ? undefined : -1"
                            class="h-9 font-medium text-sidebar-foreground/85 hover:bg-sidebar-accent/70 data-[active=true]:bg-sidebar-accent data-[active=true]:font-semibold data-[active=true]:text-sidebar-accent-foreground data-[active=true]:shadow-sm data-[active=true]:ring-1 data-[active=true]:ring-sidebar-border [&[data-active=true]>svg]:text-sidebar-primary"
                        >
                            <Link :href="item.href">
                                <component :is="item.icon" v-if="item.icon" />
                                <span>{{ t(item.title) }}</span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </div>
        </div>
    </SidebarGroup>
</template>
