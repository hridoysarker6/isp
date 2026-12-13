<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem, SidebarRail, SidebarTrigger } from '@/components/ui/sidebar';
import type { NavGroup, SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/vue3';
import { Building2, ChevronsUpDown, CreditCard, Gauge, Inbox, KeyRound, LayoutGrid, LogOut, Package, Receipt, ScrollText, ShieldCheck, Users } from 'lucide-vue-next';

const page = usePage<SharedData>();

// Menu entries appear only for the roles that may open them; the server still checks every request.
const groups: NavGroup[] = [
    { label: 'Overview', items: [{ title: 'Dashboard', href: '/dashboard', icon: LayoutGrid, permission: 'tenants.view' }] },
    {
        label: 'ISPs',
        items: [
            { title: 'All ISPs', href: '/tenants', icon: Building2, permission: 'tenants.view' },
            { title: 'Applications', href: '/applications', icon: Inbox, permission: 'tenants.view' },
        ],
    },
    {
        label: 'Subscriptions',
        items: [
            { title: 'Subscriptions', href: '/subscriptions', icon: CreditCard, permission: 'tenants.view' },
            { title: 'Payments', href: '/payments', icon: Receipt, permission: 'tenants.view' },
            { title: 'Usage alerts', href: '/usage', icon: Gauge, permission: 'tenants.view' },
            { title: 'Plans', href: '/plans', icon: Package, permission: 'saas.manage' },
        ],
    },
    {
        label: 'Platform',
        items: [
            { title: 'Staff', href: '/staff', icon: Users, permission: 'staff.manage' },
            { title: 'Audit log', href: '/audit', icon: ScrollText, permission: 'platform.audit' },
        ],
    },
    { label: 'My account', items: [{ title: 'Password & profile', href: '/account', icon: KeyRound }] },
];
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem class="flex items-center gap-1">
                    <SidebarMenuButton size="lg" as-child class="flex-1">
                        <Link href="/dashboard">
                            <div class="flex aspect-square size-8 items-center justify-center rounded-lg bg-sidebar-primary text-sidebar-primary-foreground"><ShieldCheck class="size-5" /></div>
                            <div class="ml-1 grid flex-1 text-left text-sm leading-tight">
                                <span class="truncate font-semibold">{{ page.props.name }}</span>
                                <span class="truncate text-xs text-muted-foreground">Platform admin</span>
                            </div>
                        </Link>
                    </SidebarMenuButton>
                    <SidebarTrigger class="shrink-0 text-sidebar-foreground/60 group-data-[collapsible=icon]:hidden" />
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent class="scrollbar-thin">
            <NavMain :groups="groups" storage-key="nav-folded:platform" />
        </SidebarContent>

        <SidebarFooter>
            <SidebarMenu>
                <SidebarMenuItem>
                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <SidebarMenuButton size="lg" class="data-[state=open]:bg-sidebar-accent data-[state=open]:text-sidebar-accent-foreground">
                                <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-xs font-semibold text-primary">{{ (page.props.auth.user?.name ?? '?').charAt(0) }}</span>
                                <div class="grid flex-1 text-left text-sm leading-tight">
                                    <span class="truncate font-medium">{{ page.props.auth.user?.name }}</span>
                                    <span class="truncate text-xs text-muted-foreground">{{ page.props.auth.user?.email }}</span>
                                </div>
                                <ChevronsUpDown class="ml-auto size-4" />
                            </SidebarMenuButton>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent class="w-[--radix-dropdown-menu-trigger-width] min-w-56 rounded-lg" side="top" align="end" :side-offset="4">
                            <DropdownMenuLabel class="font-normal text-muted-foreground">{{ page.props.auth.user?.email }}</DropdownMenuLabel>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem @select="router.get('/account')"><KeyRound class="mr-2 size-4" />Change password</DropdownMenuItem>
                            <DropdownMenuItem @select="router.post('/logout')"><LogOut class="mr-2 size-4" />Log out</DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarFooter>
        <SidebarRail />
    </Sidebar>
    <slot />
</template>
