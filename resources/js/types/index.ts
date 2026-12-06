import type { LucideIcon } from 'lucide-vue-next';

export interface Auth {
    user: User;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    href: string;
    icon?: LucideIcon;
}

export interface NavGroup {
    label: string;
    items: NavItem[];
}

export interface SharedData {
    name: string;
    tenant: { name: string; slug: string } | null;
    auth: Auth;
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string;
    avatar?: string;
}

export type BreadcrumbItemType = BreadcrumbItem;
