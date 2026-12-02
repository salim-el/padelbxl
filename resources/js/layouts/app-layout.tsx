import { FlashMessages } from '@/components/flash-messages';
import AppLayoutTemplate from '@/layouts/app/app-sidebar-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, usePage } from '@inertiajs/react';

interface AppLayoutProps {
    children: React.ReactNode;
    breadcrumbs?: BreadcrumbItem[];
}

export default function AppLayout({ children, breadcrumbs, ...props }: AppLayoutProps) {
    const { auth } = usePage<SharedData>().props;

    return (
        <AppLayoutTemplate breadcrumbs={breadcrumbs} {...props}>
            {/* Espaces privés (joueur, gérant) : hors de Google (T17). Le planning, public, reste indexable pour un visiteur. */}
            {auth.user && (
                <Head>
                    <meta name="robots" content="noindex" />
                </Head>
            )}
            <FlashMessages />
            {children}
        </AppLayoutTemplate>
    );
}
