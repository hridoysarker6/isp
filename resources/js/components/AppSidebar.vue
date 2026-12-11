<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import type { NavGroup } from '@/types';
import { Link } from '@inertiajs/vue3';
import { Activity, BarChart3, ClipboardCheck, CreditCard, Handshake, LifeBuoy, Building2, Contact, FileText, FileUp, Globe, Inbox, KeyRound, MessageSquare, Wallet, Smartphone, LayoutGrid, Package, Router, Fingerprint, Palette, ScrollText, Settings, ShieldCheck, Target, UserRound, Users , Rocket, Receipt, Banknote, HardDrive, Radio, Network, Ticket, BadgePercent } from 'lucide-vue-next';
import AppLogo from './AppLogo.vue';

// Modules appear here as they are built; every item must point at a real page.
const groups: NavGroup[] = [
    { label: 'Overview', items: [{ title: 'Dashboard', href: '/dashboard', icon: LayoutGrid }, { title: 'Approvals', href: '/admin/approvals', icon: ClipboardCheck }] },
    {
        label: 'Customers',
        items: [{ title: 'Customers', href: '/customers', icon: Contact, permission: 'customers.view' }],
    },
    {
        label: 'Billing',
        items: [
            { title: 'Invoices', href: '/admin/billing', icon: FileText, permission: 'invoices.view' },
            { title: 'Payments', href: '/admin/payments', icon: Wallet, permission: 'payments.view' },
            { title: 'Unmatched payments', href: '/admin/unmatched', icon: Inbox, permission: 'unmatched.view' },
            { title: 'SMS', href: '/admin/sms', icon: MessageSquare, permission: 'sms.logs.view' },
            { title: 'Resellers', href: '/admin/resellers', icon: Handshake, permission: 'resellers.view' },
            { title: 'Expenses', href: '/admin/expenses', icon: Receipt, permission: 'expenses.create' },
            { title: 'Payroll', href: '/admin/payroll', icon: Banknote, permission: 'hr.salary.view' },
            { title: 'Investments', href: '/admin/investments', icon: HardDrive, permission: 'expenses.create' },
            { title: 'Reports', href: '/admin/reports', icon: BarChart3, permission: 'reports.financial' },
        ],
    },
    {
        label: 'Service',
        items: [
            { title: 'Service automation', href: '/admin/service', icon: Activity, permission: 'service.hold.manual' },
            { title: 'Tickets', href: '/admin/tickets', icon: LifeBuoy, permission: 'tickets.view' },
            { title: 'OLT / ONU', href: '/admin/olts', icon: Radio, permission: 'olt.view' },
            { title: 'Network diagram', href: '/admin/network-diagram', icon: Network, permission: 'olt.view' },
            { title: 'Discounts', href: '/admin/discounts', icon: BadgePercent, permission: 'discounts.apply' },
            { title: 'Hotspot vouchers', href: '/admin/vouchers', icon: Ticket, permission: 'vouchers.view' },
            { title: 'Inventory', href: '/admin/inventory', icon: Package, permission: 'inventory.view' },
        ],
    },
    {
        label: 'Administration',
        items: [
            { title: 'Branches & areas', href: '/admin/org', icon: Building2, permission: 'org.manage' },
            { title: 'Import customers', href: '/admin/imports', icon: FileUp, permission: 'migration.run' },
            { title: 'Go-live', href: '/admin/cutover', icon: Rocket, permission: 'migration.run' },
            { title: 'Packages', href: '/admin/packages', icon: Package, permission: 'packages.view' },
            { title: 'Staff', href: '/admin/users', icon: Users, permission: 'users.manage' },
            { title: 'Collectors', href: '/admin/collectors', icon: Wallet, permission: 'collectors.manage' },
            { title: 'Phones', href: '/admin/devices', icon: Smartphone, permission: 'devices.manage' },
            { title: 'Website', href: '/admin/website', icon: Globe, permission: 'settings.ui_branding' },
            { title: 'Settings', href: '/admin/settings', icon: Settings, permission: 'settings.billing' },
            { title: 'Online payments', href: '/admin/gateways', icon: CreditCard, permission: 'gateways.configure' },
            { title: 'Targets & discounts', href: '/admin/targets', icon: Target, permission: 'discounts.apply' },
            { title: 'Routers', href: '/admin/routers', icon: Router, permission: 'routers.view' },
            { title: 'IP log', href: '/admin/compliance', icon: Fingerprint, permission: 'compliance.ip_lookup' },
            { title: 'Roles & rights', href: '/admin/roles', icon: KeyRound, permission: 'roles.manage' },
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
