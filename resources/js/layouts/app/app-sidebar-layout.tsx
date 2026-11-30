import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { type BreadcrumbItem } from '@/types';

export default function AppSidebarLayout({ children, breadcrumbs = [] }: { children: React.ReactNode; breadcrumbs?: BreadcrumbItem[] }) {
    return (
        <AppShell variant="sidebar">
            <AppSidebar />
            <AppContent variant="sidebar">
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                {/* T10 : 1180 px au plus. Ces 24 px et le p-4 de chaque page font 40 px de marge, 16 px au téléphone. */}
                <div className="mx-auto flex w-full max-w-[1180px] flex-1 flex-col md:px-6">{children}</div>
            </AppContent>
        </AppShell>
    );
}
