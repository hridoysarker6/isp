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
    /** Permission code that must be held for the item to show (docs/13). */
    permission?: string;
}

export interface NavGroup {
    label: string;
    items: NavItem[];
}

export interface SharedData {
    name: string;
    tenant: { name: string; slug: string } | null;
    auth: Auth;
    permissions: string[];
    locale: string;
    timezone: string;
    numerals: string;
    translations: Record<string, string>;
    branding: { accent: string; logo_url: string | null; display_name: string | null } | null;
    impersonating: { expires_at: number } | null;
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string | null;
    phone: string | null;
    avatar?: string;
}

export type BreadcrumbItemType = BreadcrumbItem;
