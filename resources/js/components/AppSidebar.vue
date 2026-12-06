<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import type { NavGroup } from '@/types';
import { Link } from '@inertiajs/vue3';
import { LayoutGrid, Palette, ScrollText, ShieldCheck, UserRound, Users } from 'lucide-vue-next';
import AppLogo from './AppLogo.vue';

// Modules appear here as they are built; every item must point at a real page.
const groups: NavGroup[] = [
    { label: 'Overview', items: [{ title: 'Dashboard', href: '/dashboard', icon: LayoutGrid }] },
    {
        label: 'Administration',
        items: [
            { title: 'Staff', href: '/admin/users', icon: Users, permission: 'users.manage' },
            { title: 'Audit log', href: '/admin/audit', icon: ScrollText, permission: 'audit.view' },
        ],
    },
    {
        label: 'My account',
        items: [
            { title: 'Profile', href: '/settings/profile', icon: UserRound },
            { title: 'Password', href: '/settings/password', icon: ShieldCheck },
            { title: 'Appearance', href: '/settings/appearance', icon: Palette },
        ],
    },
];
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="route('dashboard')">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :groups="groups" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
