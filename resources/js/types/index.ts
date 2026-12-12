import { LucideIcon } from 'lucide-react';

export interface Auth {
    user: User;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
}

export interface SharedData {
    name: string;
    quote: { message: string; author: string };
    auth: Auth;
    locale: 'fr' | 'nl' | 'en';
    // F35 : traductions corrigées par l'administrateur, clé = texte français.
    translations: Record<string, string>;
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    // Non partagés depuis la minimisation de auth.user (HandleInertiaRequests).
    created_at?: string;
    updated_at?: string;
    [key: string]: unknown; // This allows for additional properties...
}
