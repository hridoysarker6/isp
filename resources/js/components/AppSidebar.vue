<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem, SidebarRail, SidebarTrigger } from '@/components/ui/sidebar';
import type { NavGroup } from '@/types';
import { Link } from '@inertiajs/vue3';
import { Activity, BarChart3, ClipboardCheck, CreditCard, Handshake, LifeBuoy, Building2, Contact, FileText, FileUp, Globe, Inbox, KeyRound, MessageSquare, Wallet, Smartphone, LayoutGrid, Package, Router, Fingerprint, Palette, ScrollText, Settings, ShieldCheck, Target, UserRound, Users , Rocket, Receipt, Banknote, HardDrive, Radio, Network, Ticket, BadgePercent } from 'lucide-vue-next';
import AppLogo from './AppLogo.vue';

// Modules appear here as they are built; every item must point at a real page.
const groups: NavGroup[] = [
    { label: 'Overview', items: [{ title: 'Dashboard', href: '/dashboard', icon: LayoutGrid }, { title: 'Approvals', href: '/admin/approvals', icon: ClipboardCheck }] },
    {
        label: 'Customers',
        items: [
            { title: 'Customers', href: '/customers', icon: Contact, permission: 'customers.view' },
            { title: 'Service automation', href: '/admin/service', icon: Activity, permission: 'service.hold.manual' },
            { title: 'Tickets', href: '/admin/tickets', icon: LifeBuoy, permission: 'tickets.view' },
            { title: 'Hotspot vouchers', href: '/admin/vouchers', icon: Ticket, permission: 'vouchers.view' },
        ],
    },
    {
        label: 'Billing',
        items: [
            { title: 'Invoices', href: '/admin/billing', icon: FileText, permission: 'invoices.view' },
            { title: 'Payments', href: '/admin/payments', icon: Wallet, permission: 'payments.view' },
            { title: 'Unmatched payments', href: '/admin/unmatched', icon: Inbox, permission: 'unmatched.view' },
            { title: 'Discounts', href: '/admin/discounts', icon: BadgePercent, permission: 'discounts.apply' },
            { title: 'Resellers', href: '/admin/resellers', icon: Handshake, permission: 'resellers.view' },
            { title: 'Collectors', href: '/admin/collectors', icon: Wallet, permission: 'collectors.manage' },
            { title: 'SMS', href: '/admin/sms', icon: MessageSquare, permission: 'sms.logs.view' },
        ],
    },
    {
        label: 'Accounts',
        items: [
            { title: 'Expenses', href: '/admin/expenses', icon: Receipt, permission: 'expenses.create' },
            { title: 'Payroll', href: '/admin/payroll', icon: Banknote, permission: 'hr.salary.view' },
            { title: 'Investments', href: '/admin/investments', icon: HardDrive, permission: 'expenses.create' },
            { title: 'Inventory', href: '/admin/inventory', icon: Package, permission: 'inventory.view' },
        ],
    },
    {
        label: 'Reports',
        items: [
            { title: 'Reports', href: '/admin/reports', icon: BarChart3, permission: 'reports.financial' },
            { title: 'Reports & graphs', href: '/admin/analytics', icon: BarChart3, permission: 'reports.operational' },
            { title: 'Targets & discounts', href: '/admin/targets', icon: Target, permission: 'discounts.apply' },
        ],
    },
    {
        label: 'Network',
        items: [
            { title: 'Routers', href: '/admin/routers', icon: Router, permission: 'routers.view' },
            { title: 'OLT / ONU', href: '/admin/olts', icon: Radio, permission: 'olt.view' },
            { title: 'Network diagram', href: '/admin/network-diagram', icon: Network, permission: 'olt.view' },
            { title: 'IP log', href: '/admin/compliance', icon: Fingerprint, permission: 'compliance.ip_lookup' },
        ],
    },
    {
        label: 'Administration',
        items: [
            { title: 'Packages', href: '/admin/packages', icon: Package, permission: 'packages.view' },
            { title: 'Branches & areas', href: '/admin/org', icon: Building2, permission: 'org.manage' },
            { title: 'Staff', href: '/admin/users', icon: Users, permission: 'users.manage' },
            { title: 'Roles & rights', href: '/admin/roles', icon: KeyRound, permission: 'roles.manage' },
            { title: 'Phones', href: '/admin/devices', icon: Smartphone, permission: 'devices.manage' },
            { title: 'Online payments', href: '/admin/gateways', icon: CreditCard, permission: 'gateways.configure' },
            { title: 'Website', href: '/admin/website', icon: Globe, permission: 'settings.ui_branding' },
            { title: 'Settings', href: '/admin/settings', icon: Settings, permission: 'settings.billing' },
            { title: 'Import customers', href: '/admin/imports', icon: FileUp, permission: 'migration.run' },
            { title: 'Go-live', href: '/admin/cutover', icon: Rocket, permission: 'migration.run' },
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
                <SidebarMenuItem class="flex items-center gap-1">
                    <SidebarMenuButton size="lg" as-child class="flex-1">
                        <Link :href="route('dashboard')">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                    <SidebarTrigger class="shrink-0 text-sidebar-foreground/60 group-data-[collapsible=icon]:hidden" />
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent class="scrollbar-thin">
            <NavMain :groups="groups" storage-key="nav-folded:isp" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
        <SidebarRail />
    </Sidebar>
    <slot />
</template>
